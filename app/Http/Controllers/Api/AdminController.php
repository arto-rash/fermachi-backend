<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Enums\ApprovalState;
use App\Enums\ApprovalStatus;
use App\Enums\AuctionStatus;
use App\Enums\BookingStatus;
use App\Enums\ListingType;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Http\Resources\EquipmentResource;
use App\Http\Resources\FarmResource;
use App\Http\Resources\JobOfferResource;
use App\Http\Resources\ListingResource;
use App\Http\Resources\OperatorInviteResource;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\UserResource;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Listing;
use App\Models\OwnerProfile;
use App\Models\Payment;
use App\Models\Sector;
use App\Models\User;
use App\Notifications\ListingApprovedNotification;
use App\Notifications\ListingPhotosRemovedNotification;
use App\Notifications\ListingRejectedNotification;
use App\Rules\AzerbaijaniMobile;
use App\Rules\Fin;
use App\Rules\Voen;
use App\Services\Auction\AuctionEngine;
use App\Services\Auction\AuctionRejected;
use App\Support\AdminAudit;
use App\Support\AdminInbox;
use App\Support\AzPhone;
use App\Support\Cities;
use App\Support\RegionMove;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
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

        // Staff and test accounts sit in their own tab, out of every other count.
        match ($status) {
            'test' => $query->where('is_test', true),
            'inactive' => $query->real()->where(fn ($w) => $w->whereNotNull('deleted_at')->orWhere('is_active', false)),
            'all' => $query->real(),
            default => $query->real()->whereNull('deleted_at')->where('is_active', true),
        };

        if ($request->filled('role')) {
            $query->role($request->string('role')->toString());
        }
        if ($request->filled('q')) {
            $this->matchPerson($query, '%'.$request->string('q').'%');
        }
        $this->sort($query, $request, ['created_at', 'name'], 'created_at');

        return UserResource::collection($query->paginate($this->perPage($request)));
    }

    /**
     * Full detail for one member: profile + activity aggregates + a few recent
     * bookings, for the admin user-detail page. UserResource carries the
     * profile fields (incl. sectors); this adds the counts an admin wants at a
     * glance without loading every related row.
     */
    public function showUser(User $user): JsonResponse
    {
        $user->load('roles', 'farms.sectors', 'ownerProfile', 'operatorProfile.machineTypes', 'equipment.category', 'equipment.functions');

        $customerStatuses = Booking::where('customer_id', $user->id);
        $providerStatuses = Booking::where('provider_id', $user->id);

        $recent = Booking::query()
            ->where(fn ($q) => $q->where('customer_id', $user->id)->orWhere('provider_id', $user->id)->orWhere('operator_id', $user->id))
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
            // Their machines, for the admin to check or correct.
            'equipment' => EquipmentResource::collection($user->equipment->sortBy('id')->values()),
            'stats' => [
                'farms' => $user->farms->count(),
                'listings' => Listing::where('provider_id', $user->id)->count(),
                'orders_placed' => (clone $customerStatuses)->count(),
                'jobs_taken' => (clone $providerStatuses)->count(),
                'completed' => Booking::where(fn ($q) => $q->where('customer_id', $user->id)->orWhere('provider_id', $user->id))
                    ->where('status', BookingStatus::Completed->value)->count(),
                // Net of partial refunds (a tractor job bills the area worked).
                'spent' => round((float) Payment::where('payer_id', $user->id)
                    ->where('status', PaymentStatus::Completed->value)
                    ->sum(DB::raw('amount - coalesce(refunded_amount, 0)')), 2),
                // What reached them: the payee's share, plus pay for jobs they drove.
                'earned' => round((float) Payment::where('payee_id', $user->id)
                    ->where('status', PaymentStatus::Completed->value)->sum('payout_amount')
                    + (float) Payment::where('operator_id', $user->id)
                        ->where('status', PaymentStatus::Completed->value)->sum('operator_payout_amount'), 2),
            ],
            'recent_bookings' => BookingResource::collection($recent),
        ]);
    }

    /**
     * Correct an account (FLOWS.md "Admin" → editing): the basics, the
     * account types, and the owner and operator details (created if
     * missing). Turning a tractor side on sends it for review unless it was
     * decided before. One log entry with every change from → to.
     */
    public function updateUser(Request $request, User $user): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => AzPhone::normalize($request->input('phone')) ?? $request->input('phone')]);
        }
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone' => ['sometimes', 'required', 'string', new AzerbaijaniMobile, Rule::unique('users', 'phone')->ignore($user->id)],
            'email' => ['sometimes', 'nullable', 'email:rfc', 'max:160', Rule::unique('users', 'email')->ignore($user->id)],
            'region' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_farmer' => ['sometimes', 'boolean'],
            'is_tractor_owner' => ['sometimes', 'boolean'],
            'is_operator' => ['sometimes', 'boolean'],
            'owner' => ['sometimes', 'array'],
            'owner.kind' => ['sometimes', Rule::in([OwnerProfile::COMPANY, OwnerProfile::PERSON])],
            'owner.business_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'owner.voen' => ['sometimes', 'nullable', new Voen],
            'owner.fin' => ['sometimes', 'nullable', new Fin],
            'owner.drives_self' => ['sometimes', 'boolean'],
            'operator' => ['sometimes', 'array'],
            'operator.licence_number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'operator.experience_years' => ['sometimes', 'nullable', 'integer', 'between:0,60'],
            'operator.radius_km' => ['sometimes', 'nullable', 'integer', 'between:1,500'],
            'operator.min_rate_per_ha' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'operator.machine_type_ids' => ['sometimes', 'array'],
            'operator.machine_type_ids.*' => ['integer', 'exists:categories,id'],
        ], [
            'email.unique' => __('auth.email_taken'),
            'phone.unique' => __('auth.phone_taken'),
        ]);

        // An account always has at least one type.
        $flags = ['is_farmer', 'is_seller', 'is_tractor_owner', 'is_operator'];
        if (! collect($flags)->contains(fn ($f) => (bool) ($data[$f] ?? $user->{$f}))) {
            throw ValidationException::withMessages(['is_farmer' => [__('messages.account_type_required')]]);
        }

        $changes = DB::transaction(function () use ($user, $data) {
            $user->load(['ownerProfile', 'operatorProfile.machineTypes']);
            $account = Arr::only($data, ['name', 'phone', 'email', 'region', 'is_farmer', 'is_tractor_owner', 'is_operator']);
            if (array_key_exists('region', $account)) {
                $account['region'] = Cities::resolve($account['region'], $user->home_lat, $user->home_lng);
                $account += RegionMove::apply($user, $user->region, $account['region']);
            }
            $user->fill($account);
            // A side switched on for the first time goes to the approvals queue.
            foreach (['is_tractor_owner' => 'owner_status', 'is_operator' => 'operator_status'] as $flag => $status) {
                if ($user->{$flag} && in_array($user->{$status}, [null, ApprovalState::None], true)) {
                    $user->forceFill([$status => ApprovalState::Pending]);
                }
            }
            $changes = $this->diff($user);
            $user->save();

            if (isset($data['owner'])) {
                $profile = $user->ownerProfile ?? $user->ownerProfile()->make(['kind' => OwnerProfile::PERSON, 'drives_self' => false]);
                $owner = $data['owner'];
                if (isset($owner['fin'])) {
                    $owner['fin'] = strtoupper(trim($owner['fin']));
                }
                $profile->fill($owner);
                $changes += collect($this->diff($profile))->mapWithKeys(fn ($c, $k) => ["owner.$k" => $c])->all();
                $profile->save();
            }
            if (isset($data['operator'])) {
                $profile = $user->operatorProfile ?? $user->operatorProfile()->make([
                    'home_lat' => $user->home_lat, 'home_lng' => $user->home_lng,
                ]);
                $profile->fill(Arr::except($data['operator'], ['machine_type_ids']));
                $changes += collect($this->diff($profile))->mapWithKeys(fn ($c, $k) => ["operator.$k" => $c])->all();
                $profile->save();
                if (array_key_exists('machine_type_ids', $data['operator'])) {
                    $before = $profile->machineTypes()->pluck('categories.id')->sort()->values()->all();
                    // Only machine types (rental categories) count.
                    $profile->machineTypes()->sync(Category::whereIn('id', $data['operator']['machine_type_ids'])->where('type', ListingType::Rental->value)->pluck('id'));
                    $after = $profile->machineTypes()->pluck('categories.id')->sort()->values()->all();
                    if ($before !== $after) {
                        $changes['operator.machine_type_ids'] = ['from' => $before, 'to' => $after];
                    }
                }
            }

            return $changes;
        });

        if ($changes !== []) {
            AdminAudit::record($request->user(), AdminAction::UserUpdated, AdminAudit::USER, $user->id, $user->name, ['changes' => $changes]);
        }

        return $this->showUser($user->fresh());
    }

    /**
     * A model's unsaved changes as from → to, numbers as numbers.
     *
     * @return array<string, array{from: mixed, to: mixed}>
     */
    private function diff(Model $m): array
    {
        $plain = fn ($v) => match (true) {
            $v instanceof \BackedEnum => $v->value,
            $v instanceof \DateTimeInterface => $v->format(DATE_ATOM),
            is_string($v) && is_numeric($v) && ! preg_match('/^\+|^0\d/', $v) => (float) $v,
            default => $v,
        };
        $out = [];
        foreach (array_keys($m->getDirty()) as $k) {
            $from = $plain($m->getOriginal($k));
            $to = $plain($m->getAttribute($k));
            if (json_encode($from) !== json_encode($to)) {
                $out[$k] = ['from' => $from, 'to' => $to];
            }
        }

        return $out;
    }

    /** Mark or unmark a staff/test account (out of counts, stats and exports). */
    public function markTest(Request $request, User $user): UserResource
    {
        $data = $request->validate(['is_test' => ['required', 'boolean']]);
        $user->forceFill(['is_test' => $data['is_test']])->save();
        Cache::forget('admin.stats.v8');

        AdminAudit::record($request->user(), AdminAction::UserUpdated, AdminAudit::USER, $user->id, $user->name,
            ['changes' => ['is_test' => $data['is_test']]]);

        return UserResource::make($user->load('roles'));
    }

    public function suspendUser(Request $request, User $user): UserResource
    {
        $user->update([
            'is_active' => false,
            'suspended_at' => now(),
        ]);

        $user->tokens()->delete();

        AdminAudit::record($request->user(), AdminAction::UserSuspended, AdminAudit::USER, $user->id, $user->name);

        return UserResource::make($user);
    }

    public function reactivateUser(Request $request, User $user): UserResource
    {
        $user->update([
            'is_active' => true,
            'suspended_at' => null,
        ]);

        AdminAudit::record($request->user(), AdminAction::UserReactivated, AdminAudit::USER, $user->id, $user->name);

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

        AdminAudit::record($request->user(), AdminAction::UserRestored, AdminAudit::USER, $user->id, $user->name);

        return UserResource::make($user->load('roles', 'farms.sectors'));
    }

    public function bookings(Request $request): AnonymousResourceCollection
    {
        $query = Booking::query()->with(['customer.roles', 'provider.roles', 'listing', 'category']);

        if ($request->boolean('attention')) {
            $query = AdminInbox::bookingsNeedingAttention()->with(['customer.roles', 'provider.roles', 'listing', 'category']);
        }
        // Test accounts' jobs stay out of the list, its counts and the exports.
        $query->real();
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        if ($request->filled('kind')) {
            $query->where('kind', $request->string('kind'));
        }
        if ($request->filled('q')) {
            $q = '%'.$request->string('q').'%';
            $query->where(fn ($w) => $w->where('reference', 'ilike', $q)
                ->orWhereHas('customer', fn ($u) => $this->matchPerson($u, $q))
                ->orWhereHas('provider', fn ($u) => $this->matchPerson($u, $q))
                ->orWhereHas('listing', fn ($l) => $l->where('title', 'ilike', $q)));
        }
        $this->dateRange($query, $request, 'requested_at');
        $this->sort($query, $request, ['requested_at', 'scheduled_for', 'final_price', 'agreed_price'], 'requested_at');

        $page = $query->paginate($this->perPage($request));
        $reasons = AdminInbox::bookingReasons($page->getCollection()->pluck('id')->all());
        $page->getCollection()->each(fn ($b) => $b->setAttribute('attention_reason', $reasons[$b->id] ?? null));

        return BookingResource::collection($page);
    }

    /** One booking, read-only, with its payments, for the admin detail page. */
    public function showBooking(Booking $booking): JsonResponse
    {
        $booking->load(['customer.roles', 'provider.roles', 'listing', 'category', 'payments', 'farm', 'auction', 'equipment', 'operator']);
        $booking->setAttribute('attention_reason', AdminInbox::bookingReasons([$booking->id])[$booking->id] ?? null);

        $extra = ['payments' => PaymentResource::collection($booking->payments->sortByDesc('id')->values())];
        // A tractor job: every offer and operator invite, newest first.
        if ($booking->isTractorJob()) {
            $extra['offers'] = JobOfferResource::collection($booking->offers()->with(['provider', 'equipment', 'booking'])->latest('id')->get());
            $extra['invites'] = OperatorInviteResource::collection($booking->operatorInvites()->with(['owner', 'operator', 'booking.category', 'booking.farm', 'booking.equipment'])->latest('id')->get());
        }

        return BookingResource::make($booking)->additional($extra)->response();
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
        foreach (['type', 'sale_mode'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->string($field)->toString());
            }
        }
        if ($request->filled('category_id')) {
            $query->ofCategory($request->integer('category_id'));
        }
        if ($request->filled('q')) {
            $raw = trim($request->string('q')->toString());
            $q = '%'.$raw.'%';
            $query->where(fn ($w) => $w->where('title', 'ilike', $q)
                ->when(ctype_digit($raw), fn ($i) => $i->orWhere('id', (int) $raw))
                ->orWhereHas('provider', fn ($u) => $this->matchPerson($u, $q)));
        }

        // The pending queue serves the longest-waiting submission first.
        if ($status === ApprovalStatus::Pending->value && ! $request->filled('sort')) {
            $query->orderByRaw('submitted_at asc nulls last')->orderBy('id');
        } else {
            $this->sort($query, $request, ['created_at', 'submitted_at', 'approved_at', 'price', 'title'], 'created_at');
        }

        return ListingResource::collection($query->paginate($this->perPage($request)));
    }

    /**
     * Full submission for the admin review page (any approval status). A
     * pending listing also carries its place in the queue, so the review page
     * can step to the next one without going back to the list.
     */
    public function showListing(Listing $listing): ListingResource
    {
        $listing->load(['provider', 'category', 'latestAuction']);

        if ($listing->approval_status === ApprovalStatus::Pending && ! $listing->trashed()) {
            $ids = AdminInbox::pendingListings()->pluck('id')->all();
            $at = array_search($listing->id, $ids, true);
            if ($at !== false) {
                $listing->setAttribute('moderation_queue', [
                    'position' => $at + 1,
                    'total' => count($ids),
                    'prev_id' => $ids[$at - 1] ?? null,
                    'next_id' => $ids[$at + 1] ?? null,
                ]);
            }
        }

        return ListingResource::make($listing);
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
        // HƏRRAC (disabled): approving a lot no longer starts a run.
        // if ($listing->isAuction() && $listing->auctionRunsExhausted()
        //     && $listing->latestAuction?->status === AuctionStatus::Draft) {
        //     throw AuctionRejected::runLimitReached(
        //         (int) $listing->auction_runs_used,
        //         $listing->auctionRunsAllowed(),
        //     );
        // }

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
        // HƏRRAC (disabled): auctions are frozen, so approval never starts one.
        $startedLive = false;
        // $auction = $listing->isAuction() ? $listing->latestAuction : null;
        // $startedLive = false;
        // if ($auction && $auction->status === AuctionStatus::Draft) {
        //     $started = app(AuctionEngine::class)->start($auction);
        //     $startedLive = $started->status === AuctionStatus::Live;
        //     // The attempt was claimed on the row, not on this instance.
        //     $listing->refresh();
        // }
        if (! $startedLive) {
            $listing->provider?->notify(new ListingApprovedNotification($listing, $data['note'] ?? null));
        }
        if ($removedCount > 0) {
            $listing->provider?->notify(
                new ListingPhotosRemovedNotification($listing, $removedCount, trim((string) $data['photos_reason'])),
            );
        }

        AdminAudit::record($request->user(), AdminAction::ListingApproved, AdminAudit::LISTING, $listing->id, $listing->title, array_filter([
            'note' => $data['note'] ?? null,
            'photos_removed' => $removedCount ?: null,
            'photos_reason' => $removedCount ? trim((string) $data['photos_reason']) : null,
            'started_live' => $startedLive ?: null,
        ]));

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

        $from = $listing->auction_runs_allowed;
        $listing->update([
            'auction_runs_allowed' => $data['allowed'],
            'auction_runs_granted_by' => $data['allowed'] === null ? null : $request->user()->id,
            'auction_runs_granted_at' => $data['allowed'] === null ? null : now(),
        ]);

        AdminAudit::record($request->user(), AdminAction::ListingAuctionRunsSet, AdminAudit::LISTING, $listing->id, $listing->title, [
            'from' => $from,
            'to' => $data['allowed'],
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

        AdminAudit::record($request->user(), AdminAction::ListingRejected, AdminAudit::LISTING, $listing->id, $listing->title, [
            'reason' => $data['reason'],
        ]);

        return ListingResource::make($listing->load(['provider', 'category']));
    }

    public function payments(Request $request): AnonymousResourceCollection
    {
        // Test accounts' payments stay out of the list, the totals and the exports.
        $query = Payment::query()->real()->with(['booking', 'payer', 'payee']);

        foreach (['method', 'booking_id'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->string($field)->toString());
            }
        }
        // Köməkçi Pro payments carry metadata.purpose; everything else is a job's.
        if ($request->input('purpose') === 'ai') {
            $query->where('metadata->purpose', 'ai_subscription');
        } elseif ($request->input('purpose') === 'booking') {
            $query->where(fn ($w) => $w->whereNull('metadata->purpose')->orWhere('metadata->purpose', '!=', 'ai_subscription'));
        }
        if ($request->filled('q')) {
            $q = '%'.$request->string('q').'%';
            $query->where(fn ($w) => $w->where('reference', 'ilike', $q)
                ->orWhere('provider_reference', 'ilike', $q)
                ->orWhereHas('booking', fn ($b) => $b->where('reference', 'ilike', $q))
                ->orWhereHas('payer', fn ($u) => $this->matchPerson($u, $q))
                ->orWhereHas('payee', fn ($u) => $this->matchPerson($u, $q)));
        }
        $this->dateRange($query, $request, 'created_at');

        // Sums by status over the whole filtered set (not just this page), so
        // the cards above the table mean the same thing on every page.
        $totals = (clone $query)->reorder()->toBase()
            ->selectRaw('status, SUM(amount) as amount, SUM(COALESCE(refunded_amount, 0)) as refunded, COUNT(*) as count')
            ->groupBy('status')->get()
            ->mapWithKeys(fn ($r) => [$r->status => [
                'amount' => (float) $r->amount,
                'refunded' => (float) $r->refunded,
                'count' => (int) $r->count,
            ]]);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }
        $this->sort($query, $request, ['created_at', 'amount', 'processed_at'], 'created_at');

        return PaymentResource::collection($query->paginate($this->perPage($request)))
            ->additional(['meta' => ['totals' => $totals]]);
    }

    // ---- List helpers -----------------------------------------------------------

    /** Name, phone or email contains the term. */
    private function matchPerson($users, string $like)
    {
        return $users->where(fn ($w) => $w->where('name', 'ilike', $like)
            ->orWhere('phone', 'ilike', $like)
            ->orWhere('email', 'ilike', $like));
    }

    private function dateRange($query, Request $request, string $column): void
    {
        if ($request->filled('from')) {
            $query->where($column, '>=', $request->date('from')->startOfDay());
        }
        if ($request->filled('to')) {
            $query->where($column, '<=', $request->date('to')->endOfDay());
        }
    }

    /** ?sort=<allowed column>&dir=asc|desc, newest first by default. */
    private function sort($query, Request $request, array $allowed, string $default): void
    {
        $column = in_array($request->input('sort'), $allowed, true) ? $request->input('sort') : $default;
        $dir = $request->input('dir') === 'asc' ? 'asc' : 'desc';
        $query->orderByRaw("$column $dir nulls last")->orderBy('id', $dir);
    }

    public function stats(): JsonResponse
    {
        // ~15 COUNT/GROUP/SUM queries; cache the dashboard for 5 minutes so a
        // refresh-heavy admin page doesn't hammer Postgres on every load.
        // Bump the version whenever a figure below changes meaning, or the old
        // value keeps being served for another five minutes and reads as a bug.
        $stats = Cache::remember('admin.stats.v8', now()->addMinutes(5), fn () => [
            // Live accounts only. Counting suspended and deleted ones alongside
            // them made "İstifadəçilər" a number nobody could act on.
            'users' => [
                'total' => User::query()->real()->where('is_active', true)->count(),
                'members' => User::role(UserRole::Member->value)->real()->where('is_active', true)->count(),
                // From the whole table, not from whichever page the admin is
                // looking at: counting the rows on screen showed 0 admins the
                // moment you opened the Inactive tab.
                'admins' => User::role(UserRole::Admin->value)->real()->where('is_active', true)->count(),
                // Staff and test accounts: their own tab, out of every figure above.
                'test' => User::query()->withTrashed()->where('is_test', true)->count(),
                'providers' => Listing::query()->native()->distinct('provider_id')->count('provider_id'),
                'suspended' => User::real()->whereNotNull('suspended_at')->count(),
                // Suspended or deleted, i.e. what the "Inactive" tab holds.
                'inactive' => User::query()->withTrashed()->real()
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
                'total' => Booking::real()->count(),
                'pending' => Booking::real()->where('status', BookingStatus::Pending->value)->count(),
                'accepted' => Booking::real()->where('status', BookingStatus::Accepted->value)->count(),
                'in_progress' => Booking::real()->where('status', BookingStatus::InProgress->value)->count(),
                'completed' => Booking::real()->where('status', BookingStatus::Completed->value)->count(),
                'cancelled' => Booking::real()->where('status', BookingStatus::Cancelled->value)->count(),
                'by_kind' => Booking::query()->real()
                    ->selectRaw('kind, COUNT(*) as count')
                    ->groupBy('kind')
                    ->pluck('count', 'kind'),
            ],
            'payments' => [
                // Released to providers vs currently held in escrow.
                'completed_total' => (float) Payment::real()->where('status', PaymentStatus::Completed->value)->sum('amount'),
                'pending_total' => (float) Payment::real()->where('status', PaymentStatus::Held->value)->sum('amount'),
                // Cash tractor jobs done: the commission owners owe us.
                'commission_owed_total' => (float) Payment::real()->where('commission_owed', true)->where('status', PaymentStatus::Completed->value)->sum('commission_amount'),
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
