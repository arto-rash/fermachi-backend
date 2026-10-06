<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Enums\ApprovalStatus;
use App\Enums\AuctionStatus;
use App\Enums\LotGrade;
use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Requests\PlaceBidRequest;
use App\Http\Requests\RelistAuctionRequest;
use App\Http\Resources\AuctionResource;
use App\Http\Resources\BidResource;
use App\Models\Auction;
use App\Models\MetricEvent;
use App\Services\Auction\AuctionEngine;
use App\Support\AdminAudit;
use App\Support\AdminInbox;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @group Auctions (Hərrac)
 *
 * Browse lots, bid, watch, and (as the seller) manage a run. Browsing is
 * public; every mutation goes through AuctionEngine, which owns the rules.
 */
class AuctionController extends Controller
{
    use Paginates;

    protected const RELATIONS = ['listing.category.parent.parent', 'listing.provider.roles', 'bidders', 'event'];

    public function __construct(protected AuctionEngine $engine) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['live', 'scheduled', 'ended', 'all'])],
            'segment' => ['nullable', Rule::in(['machinery', 'services', 'supplies'])],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'event_id' => ['nullable', 'integer', 'exists:auction_events,id'],
            'grade' => ['nullable', Rule::in(LotGrade::values())],
            'buy_now' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:120'],
            'sort' => ['nullable', Rule::in(['ending_soon', 'newest', 'price_asc', 'price_desc'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = $this->visible($request)->with(self::RELATIONS);

        match ($request->input('status', 'live')) {
            'scheduled' => $query->where('status', AuctionStatus::Scheduled->value),
            'ended' => $query->ended(),
            'all' => $query,
            default => $query->where('status', AuctionStatus::Live->value),
        };

        if ($request->filled('event_id')) {
            $query->where('event_id', $request->integer('event_id'));
        }

        // Lots a buyer can take home today rather than in two months.
        if ($request->boolean('buy_now')) {
            $query->whereNotNull('buy_now_price')->where('bid_count', 0);
        }

        if ($request->filled('segment') || $request->filled('category_id') || $request->filled('q') || $request->filled('grade')) {
            $query->whereHas('listing', function ($l) use ($request) {
                if ($request->filled('segment')) {
                    $l->inSegment($request->string('segment')->toString());
                }
                if ($request->filled('category_id')) {
                    $l->ofCategory($request->integer('category_id'));
                }
                if ($request->filled('grade')) {
                    $l->where('lot_grade', $request->string('grade')->toString());
                }
                if ($request->filled('q')) {
                    $l->where('title', 'ilike', '%'.$request->string('q').'%');
                }
            });
        }

        match ($request->input('sort', 'ending_soon')) {
            'newest' => $query->orderByDesc('starts_at')->orderByDesc('id'),
            'price_asc' => $query->orderByRaw('coalesce(current_price, starting_price) asc')->orderBy('ends_at'),
            'price_desc' => $query->orderByRaw('coalesce(current_price, starting_price) desc')->orderBy('ends_at'),
            // Live lots first by closest close, then upcoming, then the past (latest first).
            default => $query
                ->orderByRaw("case status when 'live' then 0 when 'scheduled' then 1 else 2 end")
                ->orderByRaw("case when status in ('live', 'scheduled') then ends_at end asc")
                ->orderByRaw("case when status not in ('live', 'scheduled') then closed_at end desc nulls last"),
        };

        return AuctionResource::collection($query->paginate($this->perPage($request)));
    }

    public function show(Request $request, Auction $auction): AuctionResource
    {
        $viewer = $request->user('sanctum');
        if (! $auction->status->isPublic()) {
            abort_unless($viewer && ($viewer->id === $auction->seller_id || $viewer->isAdmin()), 404);
        }

        $this->recordView($request, $auction);

        return AuctionResource::make($this->loadForViewer($auction, $request));
    }

    public function bids(Request $request, Auction $auction): AnonymousResourceCollection
    {
        $viewer = $request->user('sanctum');
        if (! $auction->status->isPublic()) {
            abort_unless($viewer && ($viewer->id === $auction->seller_id || $viewer->isAdmin()), 404);
        }

        return BidResource::collection(
            $auction->bids()->reorder('id', 'desc')->paginate($this->perPage($request, 20, 200))
        );
    }

    /** The member's own lots: selling, bidding on, or watching. */
    public function mine(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'role' => ['nullable', Rule::in(['selling', 'bidding', 'watching'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $user = $request->user();

        $query = Auction::query()->with(self::RELATIONS)
            ->withExists(['watchers as viewer_watching' => fn ($q) => $q->where('users.id', $user->id)]);

        match ($request->input('role', 'selling')) {
            'bidding' => $query->public()->whereHas('bidders', fn ($q) => $q->where('user_id', $user->id)),
            'watching' => $query->public()->whereHas('watchers', fn ($q) => $q->where('users.id', $user->id)),
            default => $query->where('seller_id', $user->id),
        };

        return AuctionResource::collection(
            $query->orderByRaw("case status when 'live' then 0 when 'scheduled' then 1 when 'reserve_not_met' then 2 when 'sold' then 3 else 4 end")
                ->orderByDesc('id')
                ->paginate($this->perPage($request))
        );
    }

    public function bid(PlaceBidRequest $request, Auction $auction): JsonResponse
    {
        $this->authorize('bid', $auction);

        $outcome = $this->engine->placeBid($auction, $request->user(), (int) $request->integer('max_amount'));

        return AuctionResource::make($this->loadForViewer($outcome->auction, $request))
            ->additional(['outcome' => [
                'am_leading' => $outcome->amLeading,
                'reason' => $outcome->reason,
                'extended' => $outcome->extended,
            ]])
            ->response();
    }

    /**
     * Take the lot outright at the seller's price rather than waiting for the
     * sale. Same gate as a bid: it is a purchase either way.
     */
    public function buyNow(Request $request, Auction $auction): JsonResponse
    {
        $this->authorize('buyNow', $auction);

        $bought = $this->engine->buyNow($auction, $request->user());

        return AuctionResource::make($this->loadForViewer($bought, $request))->response();
    }

    public function watch(Request $request, Auction $auction): AuctionResource
    {
        $this->authorize('watch', $auction);
        $auction->watchers()->syncWithoutDetaching([$request->user()->id => ['created_at' => now()]]);

        return AuctionResource::make($this->loadForViewer($auction, $request));
    }

    public function unwatch(Request $request, Auction $auction): AuctionResource
    {
        $auction->watchers()->detach($request->user()->id);

        return AuctionResource::make($this->loadForViewer($auction, $request));
    }

    public function cancel(Request $request, Auction $auction): AuctionResource
    {
        $this->authorize('cancel', $auction);
        $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $auction = $this->engine->cancel($auction, $request->input('reason'));

        // Staff stopping somebody else's lot is logged; a seller cancelling their own is not.
        if ($request->user()->isAdmin() && $auction->seller_id !== $request->user()->id) {
            AdminAudit::record($request->user(), AdminAction::AuctionCancelled, AdminAudit::AUCTION, $auction->id,
                $auction->listing?->title, array_filter(['reason' => $request->input('reason')]));
        }

        return AuctionResource::make($this->loadForViewer($auction, $request));
    }

    public function acceptReserve(Request $request, Auction $auction): AuctionResource
    {
        $this->authorize('acceptReserve', $auction);

        $auction = $this->engine->acceptReserve($auction);

        return AuctionResource::make($this->loadForViewer($auction, $request));
    }

    public function declineReserve(Request $request, Auction $auction): AuctionResource
    {
        $this->authorize('acceptReserve', $auction);

        $auction = $this->engine->declineReserve($auction);

        return AuctionResource::make($this->loadForViewer($auction, $request));
    }

    public function relist(RelistAuctionRequest $request, Auction $auction): JsonResponse
    {
        $this->authorize('relist', $auction);

        $new = $this->engine->relist($auction, array_filter($request->validated(), fn ($v) => $v !== null));

        return AuctionResource::make($this->loadForViewer($new, $request))
            ->response()
            ->setStatusCode(201);
    }

    /** Admin oversight: every run in every state. */
    public function adminIndex(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'status' => ['nullable', Rule::in(AuctionStatus::values())],
            'event_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = $request->boolean('attention') ? AdminInbox::auctionsNeedingAttention() : Auction::query();
        $query->with(array_merge(self::RELATIONS, ['order.payments']));
        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }
        if ($request->filled('event_id')) {
            $query->where('event_id', $request->integer('event_id'));
        }
        if ($request->filled('q')) {
            $query->whereHas('listing', fn ($l) => $l->where('title', 'ilike', '%'.$request->string('q').'%'));
        }

        $page = $query->latest('id')->paginate($this->perPage($request, 20, 100));
        $reasons = AdminInbox::auctionReasons($page->getCollection()->pluck('id')->all());
        $page->getCollection()->each(fn ($a) => $a->setAttribute('attention_reason', $reasons[$a->id] ?? null));

        return AuctionResource::collection($page);
    }

    // ---- helpers ------------------------------------------------------------

    /** Public runs on approved, live listings. */
    protected function visible(Request $request): Builder
    {
        return Auction::query()
            ->public()
            ->whereHas('listing', fn ($l) => $l
                ->whereNull('listings.deleted_at')
                ->where('approval_status', ApprovalStatus::Approved->value))
            ->when($request->user('sanctum'), fn ($q, $viewer) => $q
                ->withExists(['watchers as viewer_watching' => fn ($w) => $w->where('users.id', $viewer->id)]));
    }

    protected function loadForViewer(Auction $auction, Request $request): Auction
    {
        $viewer = $request->user('sanctum');
        $auction->load(self::RELATIONS)->loadCount('watchers');

        if ($viewer) {
            $auction->loadExists(['watchers as viewer_watching' => fn ($q) => $q->where('users.id', $viewer->id)]);
            if ($viewer->id === $auction->seller_id || $viewer->id === $auction->winner_id || $viewer->isAdmin()) {
                $auction->load('order.payments');
            }
        }

        return $auction;
    }

    /** Count the open for admin stats, exactly like listing views. */
    protected function recordView(Request $request, Auction $auction): void
    {
        $viewer = $request->user('sanctum');
        if ($viewer && ($viewer->id === $auction->seller_id || $viewer->isAdmin())) {
            return;
        }
        $platform = $request->header('X-Platform');
        if ($platform !== 'mobile' && MetricEvent::isAutomatedUa($request->userAgent())) {
            return;
        }
        rescue(fn () => MetricEvent::create([
            'type' => MetricEvent::TYPE_LISTING_VIEW,
            'listing_id' => $auction->listing_id,
            'user_id' => $viewer?->id,
            'visitor_id' => substr((string) $request->header('X-Visitor-Id'), 0, 64) ?: null,
            'platform' => in_array($platform, MetricEvent::PLATFORMS, true) ? $platform : null,
            'user_agent' => substr((string) $request->userAgent(), 0, 255) ?: null,
            'created_at' => now(),
        ]), report: false);
    }
}
