<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminActionResource;
use App\Http\Resources\AuctionEventResource;
use App\Http\Resources\AuctionResource;
use App\Http\Resources\BookingResource;
use App\Http\Resources\ListingResource;
use App\Http\Resources\SupportThreadResource;
use App\Models\AdminActionLog;
use App\Support\AdminAudit;
use App\Support\AdminInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * @group Admin
 *
 * The admin work inbox (what is waiting) and the action log (what was done).
 */
class AdminInboxController extends Controller
{
    use Paginates;

    /** How many items of each queue the admin home shows. */
    private const PREVIEW = 5;

    /** Badge counts for the admin nav. Cheap COUNTs, never cached. */
    public function counts(): JsonResponse
    {
        return response()->json(['data' => AdminInbox::counts()]);
    }

    /** Counts plus the first items of every queue, for the admin home. */
    public function index(Request $request): JsonResponse
    {
        $bookings = AdminInbox::bookingsNeedingAttention()
            ->with(['customer.roles', 'provider.roles', 'listing', 'category'])
            ->orderByRaw('COALESCE(scheduled_for, requested_at) asc')
            ->limit(self::PREVIEW)->get();
        $bookingReasons = AdminInbox::bookingReasons($bookings->pluck('id')->all());
        $bookings->each(fn ($b) => $b->setAttribute('attention_reason', $bookingReasons[$b->id] ?? null));

        // HƏRRAC (disabled): no auction queue; the key stays (empty) for older clients.
        $auctions = collect();
        // $auctions = AdminInbox::auctionsNeedingAttention()
        //     ->with(['listing.provider.roles', 'event'])
        //     ->orderBy('id')
        //     ->limit(self::PREVIEW)->get();
        // $auctionReasons = AdminInbox::auctionReasons($auctions->pluck('id')->all());
        // $auctions->each(fn ($a) => $a->setAttribute('attention_reason', $auctionReasons[$a->id] ?? null));

        return response()->json([
            'data' => [
                'counts' => AdminInbox::counts(),
                // MARKET (disabled): no listing queue while the market is off.
                'listings' => config('marketplace.market_enabled')
                    ? ListingResource::collection(
                        AdminInbox::pendingListings()->with(['provider.roles', 'category'])->limit(self::PREVIEW)->get()
                    )
                    : [],
                'support' => SupportThreadResource::collection(
                    AdminInbox::awaitingSupport()->with(['user', 'latestMessage'])
                        ->orderBy('last_message_at')->limit(self::PREVIEW)->get()
                ),
                'bookings' => BookingResource::collection($bookings),
                'auctions' => AuctionResource::collection($auctions),
                // Owners and operators waiting for approval.
                'approvals' => AdminInbox::pendingApprovals()->with(['ownerProfile', 'operatorProfile.machineTypes'])
                    ->limit(self::PREVIEW)->get()
                    ->map(fn ($u) => AdminTractorController::approvalRow($request, $u))->values(),
                // HƏRRAC (disabled): restore the unpublished sales below.
                'sales' => [],
                // 'sales' => AuctionEventResource::collection(
                //     AdminInbox::unpublishedSales()->withCount('auctions')->orderBy('starts_at')->limit(self::PREVIEW)->get()
                // ),
            ],
        ]);
    }

    /**
     * The action log. Filter by who (actor_id), what (action, exact or a group
     * prefix like `listing.`), which record (subject_type + subject_id), when
     * (from/to) or the record's name (q). Newest first.
     */
    public function activity(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'actor_id' => ['nullable', 'integer'],
            'action' => ['nullable', 'string', 'max:200'],
            'subject_type' => ['nullable', Rule::in(AdminAudit::SUBJECT_TYPES)],
            'subject_id' => ['nullable', 'integer', 'required_with:subject_type'],
            'exclude' => ['nullable', 'string', 'max:200'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = AdminActionLog::query()->with('actor')->latest('created_at')->latest('id');

        if ($request->filled('actor_id')) {
            $query->where('actor_id', $request->integer('actor_id'));
        }
        // One action, a group (`listing.`), or several of either, comma-separated.
        if ($request->filled('action')) {
            $parts = array_filter(array_map('trim', explode(',', $request->string('action')->toString())));
            $query->where(function ($w) use ($parts) {
                foreach ($parts as $part) {
                    str_ends_with($part, '.')
                        ? $w->orWhere('action', 'like', $part.'%')
                        : $w->orWhere('action', $part);
                }
            });
        }
        // Comma-separated actions to leave out (the home feed skips replies).
        if ($request->filled('exclude')) {
            $query->whereNotIn('action', array_intersect(
                explode(',', $request->string('exclude')->toString()),
                AdminAction::values(),
            ));
        }
        if ($request->filled('subject_type')) {
            $query->forSubject($request->string('subject_type')->toString(), $request->integer('subject_id'));
        }
        if ($request->filled('from')) {
            $query->where('created_at', '>=', $request->date('from')->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where('created_at', '<=', $request->date('to')->endOfDay());
        }
        if ($request->filled('q')) {
            $query->where('meta->label', 'ilike', '%'.$request->string('q').'%');
        }

        return AdminActionResource::collection($query->paginate($this->perPage($request, 25)));
    }
}
