<?php

namespace App\Support;

use App\Enums\ApprovalState;
use App\Enums\ApprovalStatus;
use App\Enums\AuctionEventStatus;
use App\Enums\AuctionStatus;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Auction;
use App\Models\AuctionEvent;
use App\Models\Booking;
use App\Models\Equipment;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\SupportThread;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * The admin work inbox: what is waiting for an admin, as counts (nav badges)
 * and as the first few items of each queue (the admin home).
 *
 * Every "needs attention" rule is a named query constraint, so the count, the
 * filtered list and the reason shown on a row all come from the same SQL and
 * cannot disagree. Thresholds live in config('marketplace.admin'); the rules
 * are documented in FLOWS.md → "Admin inbox and audit".
 */
class AdminInbox
{
    /** Booking statuses that are finished: nothing left to chase. */
    private const BOOKING_TERMINAL = ['completed', 'cancelled', 'declined'];

    // ---- Queues ----------------------------------------------------------------

    /** Listings waiting for approval, longest-waiting first. */
    public static function pendingListings(): Builder
    {
        return Listing::query()->native()
            ->where('approval_status', ApprovalStatus::Pending->value)
            ->orderByRaw('submitted_at asc nulls last')
            ->orderBy('id');
    }

    /** Open support threads whose latest message is the member's. */
    public static function awaitingSupport(): Builder
    {
        return SupportThread::query()
            ->where('status', 'open')
            ->whereRaw(self::lastSenderIsMemberSql());
    }

    public static function lastSenderIsMemberSql(): string
    {
        return '(select m.sender_id from support_messages m where m.support_thread_id = support_threads.id
            order by m.created_at desc, m.id desc limit 1) = support_threads.user_id';
    }

    /**
     * Owners (company + VÖEN), operators (licence) and tractors (texpasport)
     * waiting for an admin, longest-waiting first. One row per person, even
     * when several of theirs are pending.
     */
    public static function pendingApprovals(): Builder
    {
        return User::query()
            ->where(fn ($q) => $q
                ->where(fn ($o) => $o->where('is_tractor_owner', true)->where('owner_status', ApprovalState::Pending->value))
                ->orWhere(fn ($o) => $o->where('is_operator', true)->where('operator_status', ApprovalState::Pending->value))
                ->orWhereHas('equipment', fn ($e) => self::pendingTractors($e)))
            ->orderBy('updated_at')
            ->orderBy('id');
    }

    /** Active tractors waiting for an admin's check. */
    public static function pendingTractors(Builder $q): Builder
    {
        return $q->where('is_active', true)
            ->where('approval_status', Equipment::PENDING)
            ->whereHas('category', fn ($c) => $c->where('slug', 'tractor'));
    }

    /** Bookings matching any attention rule. */
    public static function bookingsNeedingAttention(): Builder
    {
        return Booking::query()->where(function (Builder $q) {
            foreach (self::bookingRules() as $rule) {
                $q->orWhere(fn (Builder $w) => $rule($w));
            }
        });
    }

    /** Auction runs matching any attention rule. */
    public static function auctionsNeedingAttention(): Builder
    {
        return Auction::query()->where(function (Builder $q) {
            foreach (self::auctionRules() as $rule) {
                $q->orWhere(fn (Builder $w) => $rule($w));
            }
        });
    }

    /** Draft sales due to start soon that nobody has published. */
    public static function unpublishedSales(): Builder
    {
        return AuctionEvent::query()
            ->where('status', AuctionEventStatus::Draft->value)
            ->where('starts_at', '<', now()->addDays((int) config('marketplace.admin.sale_unpublished_days')));
    }

    /** @return array{listings_pending:int, support_awaiting:int, bookings_attention:int, auctions_attention:int, approvals_pending:int, total:int} */
    public static function counts(): array
    {
        $counts = [
            // MARKET (disabled): nothing to moderate while the market is off.
            'listings_pending' => config('marketplace.market_enabled') ? self::pendingListings()->count() : 0,
            'support_awaiting' => self::awaitingSupport()->count(),
            'bookings_attention' => self::bookingsNeedingAttention()->count(),
            // HƏRRAC (disabled): restore
            // self::auctionsNeedingAttention()->count() + self::unpublishedSales()->count()
            'auctions_attention' => 0,
            'approvals_pending' => self::pendingApprovals()->count(),
        ];

        return $counts + ['total' => array_sum($counts)];
    }

    // ---- Reasons ---------------------------------------------------------------

    /**
     * The first matching rule for each booking id, in rule order.
     *
     * @param  array<int>  $ids
     * @return array<int, string>
     */
    public static function bookingReasons(array $ids): array
    {
        return self::reasons(Booking::query(), self::bookingRules(), $ids);
    }

    /**
     * @param  array<int>  $ids
     * @return array<int, string>
     */
    public static function auctionReasons(array $ids): array
    {
        return self::reasons(Auction::query(), self::auctionRules(), $ids);
    }

    /**
     * @param  array<string, Closure>  $rules
     * @param  array<int>  $ids
     * @return array<int, string>
     */
    private static function reasons(Builder $base, array $rules, array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        foreach ($rules as $code => $rule) {
            $left = array_values(array_diff($ids, array_keys($out)));
            if ($left === []) {
                break;
            }
            foreach ($rule((clone $base)->whereIn('id', $left))->pluck('id') as $id) {
                $out[$id] = $code;
            }
        }

        return $out;
    }

    // ---- Rules -----------------------------------------------------------------

    /**
     * Booking rules, most urgent first (the first match is the row's reason).
     *
     * @return array<string, Closure(Builder): Builder>
     */
    public static function bookingRules(): array
    {
        $cfg = config('marketplace.admin');
        $funded = fn (Builder $p) => $p->whereIn('status', [PaymentStatus::Held->value, PaymentStatus::Completed->value]);
        $open = fn (Builder $q) => $q->whereNotIn('status', self::BOOKING_TERMINAL);

        return [
            // A payment failed recently and the order still isn't funded.
            'payment_failed' => fn (Builder $q) => $open($q)
                ->whereHas('payments', fn ($p) => $p
                    ->where('status', PaymentStatus::Failed->value)
                    ->where('created_at', '>=', now()->subDays((int) $cfg['failed_payment_days'])))
                ->whereDoesntHave('payments', $funded),

            // A farmer says they sent a bank transfer: check our account and
            // mark it received (PATCH admin/payments/{id}/received).
            'bank_transfer_pending' => fn (Builder $q) => $q
                ->where('kind', BookingKind::TractorJob->value)
                ->where('status', BookingStatus::Accepted->value)
                ->whereHas('payments', fn ($p) => $p->where('provider', Payment::PROVIDER_BANK)->where('status', PaymentStatus::Pending->value)),

            // Tractor jobs (FLOWS.md "Traktor işi"): days from the start and
            // still no operator, past the payment date, or nobody offered.
            'tractor_no_operator' => fn (Builder $q) => $q
                ->where('kind', BookingKind::TractorJob->value)
                ->whereIn('status', [BookingStatus::Accepted->value, BookingStatus::Scheduled->value])
                ->whereNull('operator_id')
                ->whereDate('start_date', '<=', now('Asia/Baku')->addDays((int) $cfg['tractor_alert_days'])->toDateString()),

            'tractor_unfunded' => fn (Builder $q) => $q
                ->where('kind', BookingKind::TractorJob->value)
                ->where('status', BookingStatus::Accepted->value)
                ->whereNotNull('operator_id')
                ->where('funding_due_at', '<', now())
                ->whereDoesntHave('payments', $funded),

            'tractor_no_offers' => fn (Builder $q) => $q
                ->where('kind', BookingKind::TractorJob->value)
                ->where('status', BookingStatus::Pending->value)
                ->whereDate('window_start', '<=', now('Asia/Baku')->addDays((int) $cfg['tractor_alert_days'])->toDateString())
                ->whereDoesntHave('offers', fn ($o) => $o->where('status', 'pending')),

            // Money is held, the start time is well past, the job has not started.
            'overdue_start' => fn (Builder $q) => $q
                ->whereIn('status', [BookingStatus::Accepted->value, BookingStatus::Scheduled->value])
                ->whereNull('started_at')
                ->where('scheduled_for', '<', now()->subHours((int) $cfg['overdue_start_hours']))
                ->whereHas('payments', fn ($p) => $p->where('status', PaymentStatus::Held->value)),

            // A price was agreed and the start passed, but nobody paid. Auction
            // orders are left out: auctions:sweep lapses those on its own.
            'unfunded_past_start' => fn (Builder $q) => $q
                ->whereIn('status', [BookingStatus::Accepted->value, BookingStatus::Scheduled->value])
                ->where('kind', '!=', BookingKind::TractorJob->value)
                ->whereNull('auction_id')
                ->whereNotNull('agreed_price')
                ->where('scheduled_for', '<', now())
                ->whereDoesntHave('payments', $funded),

            // The provider says it's done; the buyer hasn't confirmed, so escrow waits.
            'awaiting_confirmation' => fn (Builder $q) => $open($q)
                ->whereNull('customer_done_at')
                ->where('provider_done_at', '<', now()->subHours((int) $cfg['awaiting_confirmation_hours'])),

            // Funded long ago and still not done by either side.
            'stale' => fn (Builder $q) => $q
                ->whereIn('status', [BookingStatus::Accepted->value, BookingStatus::Scheduled->value, BookingStatus::InProgress->value])
                ->whereNull('provider_done_at')
                ->whereHas('payments', fn ($p) => $p
                    ->where('status', PaymentStatus::Held->value)
                    ->whereRaw('COALESCE(processed_at, created_at) < ?', [now()->subDays((int) $cfg['stale_days'])])),
        ];
    }

    /**
     * Auction-run rules, most urgent first.
     *
     * @return array<string, Closure(Builder): Builder>
     */
    public static function auctionRules(): array
    {
        $cfg = config('marketplace.admin');
        $maxRuns = (int) config('marketplace.auction.max_runs');

        return [
            // Won but not paid, and the deadline is close.
            'payment_overdue_soon' => fn (Builder $q) => $q
                ->where('status', AuctionStatus::Sold->value)
                ->where('payment_due_at', '<', now()->addHours((int) $cfg['auction_payment_due_hours']))
                ->whereDoesntHave('order.payments', fn ($p) => $p
                    ->whereIn('status', [PaymentStatus::Held->value, PaymentStatus::Completed->value])),

            // Approved but never started, usually because the run limit was hit.
            'stuck_draft' => fn (Builder $q) => $q
                ->where('status', AuctionStatus::Draft->value)
                ->whereHas('listing', fn ($l) => $l
                    ->whereNull('listings.deleted_at')
                    ->where('approval_status', ApprovalStatus::Approved->value)),

            // Fermachi's own stock that ended without a sale, with attempts left
            // and no newer run yet: an admin decides whether to put it up again.
            'relist_candidate' => fn (Builder $q) => $q
                ->whereIn('status', [AuctionStatus::Unsold->value, AuctionStatus::Unpaid->value])
                ->whereNotExists(fn ($n) => $n->from('auctions as newer')
                    ->whereColumn('newer.listing_id', 'auctions.listing_id')
                    ->whereColumn('newer.id', '>', 'auctions.id'))
                ->whereHas('listing', fn ($l) => $l
                    ->whereNull('listings.deleted_at')
                    ->where(fn ($w) => $w->whereNotNull('created_by_admin_id')
                        ->when(HouseSeller::id(), fn ($h, $house) => $h->orWhere('provider_id', $house)))
                    ->whereRaw('COALESCE(auction_runs_used, 0) < COALESCE(auction_runs_allowed, ?)', [$maxRuns])),
        ];
    }
}
