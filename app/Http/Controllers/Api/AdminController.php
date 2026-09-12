<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApprovalStatus;
use App\Enums\AuctionStatus;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Http\Resources\FarmResource;
use App\Http\Resources\ListingResource;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\UserResource;
use App\Models\Booking;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\Sector;
use App\Models\User;
use App\Notifications\ListingApprovedNotification;
use App\Notifications\ListingPhotosRemovedNotification;
use App\Notifications\ListingRejectedNotification;
use App\Services\Auction\AuctionEngine;
use App\Services\Auction\AuctionRejected;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * @group Admin
 *
 * Admin-only endpoints. All routes require the `admin` role.
 */
class AdminController extends Controller
{
    /**
     * Page size for the admin lists. Defaults to 25; callers may request more
     * (capped at 1000) so the dashboard can pull a full dataset for export.
     */
    protected function perPage(Request $request): int
    {
        return min(1000, max(1, $request->integer('per_page', 25)));
    }

    public function users(Request $request): AnonymousResourceCollection
    {
        // Eager-load roles (UserResource::getRoleNames) + farm sectors (the admin
        // list shows each member's farming sectors) so neither is an N+1.
        $query = User::query()->withTrashed()->with('roles', 'farms.sectors');

        // `status` splits the list into the two things an admin actually wants
        // to look at. It defaults to `active`, because a list that silently
        // mixed live members with suspended and deleted ones made the count at
        // the top of the page mean nothing.
        $status = $request->string('status')->toString()
            ?: ($request->string('deleted')->toString() === 'only' ? 'inactive' : 'active');

        match ($status) {
            'inactive' => $query->where(fn ($w) => $w->whereNotNull('deleted_at')->orWhere('is_active', false)),
            'all' => null,
            default => $query->whereNull('deleted_at')->where('is_active', true),
        };

        if ($request->filled('role')) {
            $query->role($request->string('role')->toString());
        }
        if ($request->filled('q')) {
            $q = $request->string('q');
            $query->where(fn ($w) => $w->where('name', 'ilike', "%$q%")
                ->orWhere('email', 'ilike', "%$q%")
                ->orWhere('phone', 'ilike', "%$q%"));
        }

        return UserResource::collection($query->latest()->paginate($this->perPage($request)));
    }

    /**
     * Full detail for one member: profile + activity aggregates + a few recent
     * bookings, for the admin user-detail page. UserResource carries the
     * profile fields (incl. sectors); this adds the counts an admin wants at a
     * glance without loading every related row.
     */
    public function showUser(User $user): JsonResponse
    {
        $user->load('roles', 'farms.sectors');

        $customerStatuses = Booking::where('customer_id', $user->id);
        $providerStatuses = Booking::where('provider_id', $user->id);

        $recent = Booking::query()
            ->where(fn ($q) => $q->where('customer_id', $user->id)->orWhere('provider_id', $user->id))
            ->with(['customer.roles', 'provider.roles', 'category'])
            ->latest('requested_at')
            ->take(8)
            ->get();

        return response()->json([
            'data' => UserResource::make($user),
            // The member's actual farms, not just how many. UserResource only
            // carries the distinct sectors across them, which told an admin a
            // member farms grain without ever showing which fields, where, or
            // how big. Already eager-loaded above, so this costs no query.
            'farms' => FarmResource::collection($user->farms),
            'stats' => [
                'farms' => $user->farms->count(),
                'listings' => Listing::where('provider_id', $user->id)->count(),
                'orders_placed' => (clone $customerStatuses)->count(),
                'jobs_taken' => (clone $providerStatuses)->count(),
                'completed' => Booking::where(fn ($q) => $q->where('customer_id', $user->id)->orWhere('provider_id', $user->id))
                    ->where('status', BookingStatus::Completed->value)->count(),
                'spent' => (float) Payment::where('payer_id', $user->id)
                    ->where('status', PaymentStatus::Completed->value)->sum('amount'),
                'earned' => (float) Payment::where('payee_id', $user->id)
                    ->where('status', PaymentStatus::Completed->value)->sum('amount'),
            ],
            'recent_bookings' => BookingResource::collection($recent),
        ]);
    }

    public function suspendUser(Request $request, User $user): UserResource
    {
        $user->update([
            'is_active' => false,
            'suspended_at' => now(),
        ]);

        $user->tokens()->delete();

        return UserResource::make($user);
    }

    public function reactivateUser(Request $request, User $user): UserResource
    {
        $user->update([
            'is_active' => true,
            'suspended_at' => null,
        ]);

        return UserResource::make($user);
    }

    /**
     * Restore a soft-deleted (self-deleted) account: clears deleted_at so the row
     * returns to normal queries. The PII was scrubbed on deletion, so it comes
     * back as a deactivated, anonymized shell (an admin can reactivate separately).
     */
    public function restoreUser(Request $request, User $user): UserResource
    {
        $user->restore();

        return UserResource::make($user->load('roles', 'farms.sectors'));
    }

    public function bookings(Request $request): AnonymousResourceCollection
    {
        $query = Booking::query()->with(['customer.roles', 'provider.roles', 'listing', 'category']);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('kind')) {
            $query->where('kind', $request->string('kind'));
        }

        return BookingResource::collection($query->latest()->paginate($this->perPage($request)));
    }

    public function listings(Request $request): AnonymousResourceCollection
    {
        // Defaults to the moderation queue (pending); pass status=all|approved|rejected to filter.
        $status = $request->filled('status')
            ? $request->string('status')->toString()
            : ApprovalStatus::Pending->value;

        // Imported partner listings are not ours to moderate and outnumber our
        // own many times over; leaving them in would drown every admin screen.
        $query = Listing::query()->native()->with(['provider.roles', 'category', 'latestAuction']);
        if ($status !== 'all') {
            $query->where('approval_status', $status);
        }

        return ListingResource::collection($query->latest()->paginate($this->perPage($request)));
    }

    /** Full submission for the admin review page (any approval status). */
    public function showListing(Listing $listing): ListingResource
    {
        return ListingResource::make($listing->load(['provider', 'category', 'latestAuction']));
    }

    public function approveListing(Request $request, Listing $listing): ListingResource
    {
        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
            'photos' => ['nullable', 'array', 'max:8'],
            'photos.*' => ['string'],
            // Required only when the admin actually removes photos (checked below).
            'photos_reason' => ['nullable', 'string', 'max:500'],
        ]);

        // Approving a lot starts a run, so refuse before the listing flips
        // rather than approving it and then failing to start the auction.
        if ($listing->isAuction() && $listing->auctionRunsExhausted()
            && $listing->latestAuction?->status === AuctionStatus::Draft) {
            throw AuctionRejected::runLimitReached(
                (int) $listing->auction_runs_used,
                $listing->auctionRunsAllowed(),
            );
        }

        $update = [
            'approval_status' => ApprovalStatus::Approved->value,
            'approved_at' => now(),
            'approved_by' => $request->user()->id,
            'rejection_reason' => null,
        ];

        // Per-image moderation: admin may keep only a subset of the submitted
        // photos. We only honour photos that were actually on the listing so the
        // payload can't inject arbitrary URLs.
        $removedCount = 0;
        if (array_key_exists('photos', $data) && is_array($data['photos'])) {
            $existing = $listing->photos ?: ($listing->photo_url ? [$listing->photo_url] : []);
            $kept = array_values(array_filter($data['photos'], fn ($p) => in_array($p, $existing, true)));
            $removedCount = max(0, count($existing) - count($kept));
            // Removing photos requires a reason the seller will see.
            if ($removedCount > 0 && trim((string) ($data['photos_reason'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    'photos_reason' => __('Add a reason for removing the photos.'),
                ]);
            }
            $update['photos'] = $kept;
            $update['photo_url'] = $kept[0] ?? null;
        }

        $listing->update($update);

        // Approving a lot starts its clock. When it goes live at once the seller
        // gets the "your auction is live" note instead of the plain approval.
        $auction = $listing->isAuction() ? $listing->latestAuction : null;
        $startedLive = false;
        if ($auction && $auction->status === AuctionStatus::Draft) {
            $started = app(AuctionEngine::class)->start($auction);
            $startedLive = $started->status === AuctionStatus::Live;
            // The attempt was claimed on the row, not on this instance.
            $listing->refresh();
        }
        if (! $startedLive) {
            $listing->provider?->notify(new ListingApprovedNotification($listing, $data['note'] ?? null));
        }
        if ($removedCount > 0) {
            $listing->provider?->notify(
                new ListingPhotosRemovedNotification($listing, $removedCount, trim((string) $data['photos_reason'])),
            );
        }

        return ListingResource::make($listing->load(['provider', 'category', 'latestAuction']));
    }

    /**
     * Give a lot more (or fewer) auction attempts. The seller is blocked at the
     * house limit; this is the deliberate, recorded way past it.
     */
    public function setAuctionRuns(Request $request, Listing $listing): ListingResource
    {
        $data = $request->validate([
            // Null puts the listing back on the house limit.
            'allowed' => ['present', 'nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $listing->update([
            'auction_runs_allowed' => $data['allowed'],
            'auction_runs_granted_by' => $data['allowed'] === null ? null : $request->user()->id,
            'auction_runs_granted_at' => $data['allowed'] === null ? null : now(),
        ]);

        return ListingResource::make($listing->load(['provider', 'category', 'latestAuction']));
    }

    public function rejectListing(Request $request, Listing $listing): ListingResource
    {
        // The seller sees the reason as a notification, so it's required.
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $listing->update([
            'approval_status' => ApprovalStatus::Rejected->value,
            'rejection_reason' => $data['reason'],
            'approved_at' => null,
            'approved_by' => null,
        ]);

        $listing->provider?->notify(new ListingRejectedNotification($listing));

        return ListingResource::make($listing->load(['provider', 'category']));
    }

    public function payments(Request $request): AnonymousResourceCollection
    {
        $query = Payment::query();

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        return PaymentResource::collection($query->latest()->paginate($this->perPage($request)));
    }

    public function stats(): JsonResponse
    {
        // ~15 COUNT/GROUP/SUM queries; cache the dashboard for 5 minutes so a
        // refresh-heavy admin page doesn't hammer Postgres on every load.
        // Bump the version whenever a figure below changes meaning, or the old
        // value keeps being served for another five minutes and reads as a bug.
        $stats = Cache::remember('admin.stats.v6', now()->addMinutes(5), fn () => [
            // Live accounts only. Counting suspended and deleted ones alongside
            // them made "İstifadəçilər" a number nobody could act on.
            'users' => [
                'total' => User::query()->where('is_active', true)->count(),
                'members' => User::role(UserRole::Member->value)->where('is_active', true)->count(),
                // From the whole table, not from whichever page the admin is
                // looking at: counting the rows on screen showed 0 admins the
                // moment you opened the Inactive tab.
                'admins' => User::role(UserRole::Admin->value)->where('is_active', true)->count(),
                'providers' => Listing::query()->native()->distinct('provider_id')->count('provider_id'),
                'suspended' => User::whereNotNull('suspended_at')->count(),
                // Suspended or deleted, i.e. what the "Inactive" tab holds.
                'inactive' => User::query()->withTrashed()
                    ->where(fn ($w) => $w->whereNotNull('deleted_at')->orWhere('is_active', false))
                    ->count(),
            ],
            // Our own marketplace only. The imported partner catalogue is
            // referral inventory, not business we transact, and it is many times
            // larger - folding it in would make every figure here meaningless.
            'listings' => [
                'total' => Listing::query()->native()->count(),
                'available' => Listing::query()->native()->available()->count(),
                'pending_approval' => Listing::query()->native()->where('approval_status', ApprovalStatus::Pending->value)->count(),
                'by_type' => Listing::query()
                    ->native()
                    ->selectRaw('type, COUNT(*) as count')
                    ->groupBy('type')
                    ->pluck('count', 'type'),
                'external' => Listing::query()->external()->available()->count(),
            ],
            'bookings' => [
                'total' => Booking::count(),
                'pending' => Booking::where('status', BookingStatus::Pending->value)->count(),
                'accepted' => Booking::where('status', BookingStatus::Accepted->value)->count(),
                'in_progress' => Booking::where('status', BookingStatus::InProgress->value)->count(),
                'completed' => Booking::where('status', BookingStatus::Completed->value)->count(),
                'cancelled' => Booking::where('status', BookingStatus::Cancelled->value)->count(),
                'by_kind' => Booking::query()
                    ->selectRaw('kind, COUNT(*) as count')
                    ->groupBy('kind')
                    ->pluck('count', 'kind'),
            ],
            'payments' => [
                // Released to providers vs currently held in escrow.
                'completed_total' => (float) Payment::where('status', PaymentStatus::Completed->value)->sum('amount'),
                'pending_total' => (float) Payment::where('status', PaymentStatus::Held->value)->sum('amount'),
            ],
            // Farming-sector distribution (which type of farming is most/least
            // used), by number of farms in each sector. Ordered most-used first.
            'sectors' => Sector::query()
                ->withCount('farms')
                ->orderByDesc('farms_count')
                ->orderBy('name')
                ->get(['id', 'slug', 'name', 'icon'])
                ->map(fn (Sector $s) => [
                    'slug' => $s->slug,
                    'name' => $s->name,
                    'icon' => $s->icon,
                    'farms' => $s->farms_count,
                ])
                ->values(),
        ]);

        return response()->json($stats);
    }
}
