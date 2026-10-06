<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Enums\ApprovalStatus;
use App\Enums\AuctionEventStatus;
use App\Enums\AuctionStatus;
use App\Enums\LotGrade;
use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Resources\AuctionEventResource;
use App\Http\Resources\AuctionResource;
use App\Models\AuctionEvent;
use App\Services\Auction\AuctionEngine;
use App\Support\AdminAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @group Auction sales
 *
 * Sales (auction events): the dated catalogues lots belong to. Public to
 * browse, and the countdown a buyer plans around; admins assemble and publish
 * them.
 */
class AuctionEventController extends Controller
{
    use Paginates;

    public function __construct(protected AuctionEngine $engine) {}

    /** Upcoming sales first, then the ones that have been held. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['open', 'closed', 'all'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = AuctionEvent::query()->public()->withCount('auctions');

        match ($request->input('status', 'open')) {
            'closed' => $query->whereIn('status', [AuctionEventStatus::Closed->value, AuctionEventStatus::Cancelled->value]),
            'all' => $query,
            default => $query->open(),
        };

        $query->orderByRaw("case status when 'live' then 0 when 'scheduled' then 1 else 2 end")
            ->orderByRaw("case when status in ('live', 'scheduled') then starts_at end asc")
            ->orderByRaw("case when status not in ('live', 'scheduled') then starts_at end desc nulls last");

        return AuctionEventResource::collection($query->paginate($this->perPage($request)));
    }

    /** One sale, by slug or id. */
    public function show(Request $request, string $event): AuctionEventResource
    {
        $sale = $this->resolve($event, $request);

        return AuctionEventResource::make($sale->loadCount('auctions'));
    }

    /** The lots in a sale, in their closing order. */
    public function lots(Request $request, string $event): AnonymousResourceCollection
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'grade' => ['nullable', Rule::in(LotGrade::values())],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $sale = $this->resolve($event, $request);
        $viewer = $request->user('sanctum');

        $query = $sale->auctions()
            ->where('status', '!=', AuctionStatus::Draft->value)
            ->whereHas('listing', fn ($l) => $l
                ->whereNull('listings.deleted_at')
                ->where('approval_status', ApprovalStatus::Approved->value))
            ->with(['listing.category.parent.parent', 'listing.provider.roles', 'bidders', 'event'])
            ->when($viewer, fn ($q) => $q
                ->withExists(['watchers as viewer_watching' => fn ($w) => $w->where('users.id', $viewer->id)]));

        if ($request->filled('q') || $request->filled('category_id') || $request->filled('grade')) {
            $query->whereHas('listing', function ($l) use ($request) {
                if ($request->filled('q')) {
                    $l->where('title', 'ilike', '%'.$request->string('q').'%');
                }
                if ($request->filled('category_id')) {
                    $l->ofCategory($request->integer('category_id'));
                }
                if ($request->filled('grade')) {
                    $l->where('lot_grade', $request->string('grade')->toString());
                }
            });
        }

        return AuctionResource::collection(
            $query->orderByRaw('lot_number asc nulls last')->orderBy('id')->paginate($this->perPage($request, 24))
        );
    }

    // ---- Admin ---------------------------------------------------------------

    public function adminIndex(Request $request): AnonymousResourceCollection
    {
        return AuctionEventResource::collection(
            AuctionEvent::query()->withCount('auctions')->latest('id')->paginate($this->perPage($request))
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $event = AuctionEvent::create($data + ['status' => AuctionEventStatus::Draft->value]);
        AdminAudit::record($request->user(), AdminAction::AuctionEventCreated, AdminAudit::AUCTION_EVENT, $event->id, $event->title);

        return AuctionEventResource::make($event->loadCount('auctions'))->response()->setStatusCode(201);
    }

    public function update(Request $request, AuctionEvent $event): AuctionEventResource
    {
        $data = $this->validated($request, $event);
        $event->update($data);
        if ($event->wasChanged()) {
            AdminAudit::record($request->user(), AdminAction::AuctionEventUpdated, AdminAudit::AUCTION_EVENT, $event->id, $event->title, [
                'fields' => array_values(array_diff(array_keys($event->getChanges()), ['updated_at'])),
            ]);
        }

        // Moving the sale date moves every lot in it: they close in their
        // numbered turn off the new date.
        if ($event->wasChanged(['ends_at', 'lot_interval_seconds'])) {
            $event->auctions()
                ->whereIn('status', [AuctionStatus::Scheduled->value, AuctionStatus::Live->value])
                ->get()
                ->each(function ($a) use ($event) {
                    $closesAt = $event->closeTimeForLot((int) ($a->lot_number ?? 1));
                    $a->forceFill(['ends_at' => $closesAt, 'original_ends_at' => $closesAt])->save();
                });
        }

        return AuctionEventResource::make($event->loadCount('auctions'));
    }

    /** Publish: the countdown starts and every approved lot opens for bids. */
    public function publish(Request $request, AuctionEvent $event): AuctionEventResource
    {
        $published = $this->engine->publishEvent($event);
        AdminAudit::record($request->user(), AdminAction::AuctionEventPublished, AdminAudit::AUCTION_EVENT, $event->id, $event->title);

        return AuctionEventResource::make($published->loadCount('auctions'));
    }

    // ---- helpers -------------------------------------------------------------

    /** @return array<string, mixed> */
    private function validated(Request $request, ?AuctionEvent $event = null): array
    {
        return $request->validate([
            'title' => [$event ? 'sometimes' : 'required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:4000'],
            'location' => ['nullable', 'string', 'max:160'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'photo_url' => ['nullable', 'string', 'max:2048'],
            'starts_at' => [$event ? 'sometimes' : 'required', 'date', 'after:now'],
            'ends_at' => [$event ? 'sometimes' : 'required', 'date', 'after_or_equal:starts_at'],
            'lot_interval_seconds' => ['nullable', 'integer', 'between:0,3600'],
            'inspection_note' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function resolve(string $event, Request $request): AuctionEvent
    {
        $sale = AuctionEvent::query()
            ->where('slug', $event)
            ->orWhere('id', ctype_digit($event) ? (int) $event : 0)
            ->firstOrFail();

        if (! $sale->status->isPublic()) {
            abort_unless($request->user('sanctum')?->isAdmin(), 404);
        }

        return $sale;
    }
}
