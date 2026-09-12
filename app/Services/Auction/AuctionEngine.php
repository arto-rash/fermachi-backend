<?php

namespace App\Services\Auction;

use App\Enums\ApprovalStatus;
use App\Enums\AuctionEventStatus;
use App\Enums\AuctionStatus;
use App\Enums\BidKind;
use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Events\AuctionClosed;
use App\Events\BidPlaced;
use App\Jobs\CloseAuction;
use App\Models\Auction;
use App\Models\AuctionBidder;
use App\Models\AuctionEvent;
use App\Models\Bid;
use App\Models\Booking;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\AuctionBoughtNowNotification;
use App\Notifications\AuctionCancelledNotification;
use App\Notifications\AuctionEndingSoonNotification;
use App\Notifications\AuctionLiveNotification;
use App\Notifications\AuctionLostNotification;
use App\Notifications\AuctionOutbidNotification;
use App\Notifications\AuctionPaymentReminderNotification;
use App\Notifications\AuctionReserveNotMetNotification;
use App\Notifications\AuctionSoldNotification;
use App\Notifications\AuctionUnpaidNotification;
use App\Notifications\AuctionUnsoldNotification;
use App\Notifications\AuctionWonNotification;
use App\Services\Payment\PaymentGateway;
use App\Support\BookingConversation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The auction domain in one place: starting the clock, proxy bidding,
 * anti-sniping, closing, reserve decisions, settlement into an order, and the
 * housekeeping sweeps. Every mutator locks the auction row inside a
 * transaction and re-reads it, so two bids (or a bid and the close) can never
 * interleave. Broadcasts and notifications fire after commit and never fail
 * the caller (a Reverb outage is reported, not raised).
 *
 * Rules of record: FLOWS.md → "Hərrac (auctions)".
 */
class AuctionEngine
{
    public function __construct(protected PaymentGateway $gateway) {}

    // ---- Clock --------------------------------------------------------------

    /**
     * Start a draft: live now, or scheduled when the seller picked a future
     * start. Called when an admin approves the listing (and on relist).
     */
    public function start(Auction $auction): Auction
    {
        $fresh = DB::transaction(function () use ($auction) {
            $a = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();
            if ($a->status !== AuctionStatus::Draft) {
                return $a; // already started: idempotent
            }

            $event = $a->event;

            // A lot filed into a sale keeps the sale's calendar: bidding opens
            // now (advance bids are collected from the day it is approved) and
            // it falls on the sale date, in its numbered turn.
            if ($event !== null && $event->ends_at !== null) {
                $a->lot_number ??= $event->nextLotNumber();
                $a->status = AuctionStatus::Live;
                $a->starts_at = now();
                $a->ends_at = $event->closeTimeForLot($a->lot_number);
            } elseif ($a->scheduled_start_at !== null && $a->scheduled_start_at->isFuture()) {
                $a->status = AuctionStatus::Scheduled;
                $a->starts_at = $a->scheduled_start_at;
                $a->ends_at = $a->starts_at->copy()->addDays((int) $a->duration_days);
            } else {
                $a->status = AuctionStatus::Live;
                $a->starts_at = now();
                $a->ends_at = $a->starts_at->copy()->addDays((int) $a->duration_days);
            }

            $a->run_no = $this->claimRun($a->listing_id);
            $a->original_ends_at = $a->ends_at;
            $a->extension_count = 0;
            $a->save();

            return $a;
        });

        if ($fresh->status === AuctionStatus::Live) {
            $this->afterLive($fresh);
        }

        return $fresh;
    }

    /**
     * Take one of the lot's auction attempts and return which one it is.
     *
     * A read-then-increment would race two starts into the same attempt, so the
     * check and the claim are a single conditional UPDATE: nothing was updated
     * means the lot is out of attempts. Only start() calls this, and start()
     * runs under the auction row's lock, so a run is counted exactly once.
     */
    protected function claimRun(int $listingId): int
    {
        $claimed = Listing::whereKey($listingId)
            ->whereRaw('auction_runs_used < coalesce(auction_runs_allowed, ?)', [
                (int) config('marketplace.auction.max_runs', 3),
            ])
            ->increment('auction_runs_used');

        if ($claimed === 0) {
            $listing = Listing::whereKey($listingId)->firstOrFail();
            throw AuctionRejected::runLimitReached(
                (int) $listing->auction_runs_used,
                $listing->auctionRunsAllowed(),
            );
        }

        return (int) Listing::whereKey($listingId)->value('auction_runs_used');
    }

    /** Promote a scheduled run whose start time has arrived. */
    public function goLive(Auction $auction): ?Auction
    {
        $fresh = DB::transaction(function () use ($auction) {
            $a = Auction::whereKey($auction->id)->lockForUpdate()->first();
            if (! $a || $a->status !== AuctionStatus::Scheduled || $a->starts_at === null || $a->starts_at->isFuture()) {
                return null;
            }
            $a->status = AuctionStatus::Live;
            $a->save();

            return $a;
        });

        if ($fresh) {
            $this->afterLive($fresh);
        }

        return $fresh;
    }

    protected function afterLive(Auction $a): void
    {
        $this->scheduleClose($a);
        $this->quietly(fn () => $a->seller?->notify(new AuctionLiveNotification($a)));
    }

    /** A delayed job closes on the second; the minute sweeper is the guarantee. */
    protected function scheduleClose(Auction $a): void
    {
        if ($a->ends_at === null) {
            return;
        }
        $this->quietly(fn () => CloseAuction::dispatch($a->id)->delay($a->ends_at));
    }

    // ---- Sales (auction events) ---------------------------------------------

    /**
     * Publish a sale: the countdown starts, its page goes public and every
     * approved lot in it opens for advance bids with the sale's close time.
     */
    public function publishEvent(AuctionEvent $event): AuctionEvent
    {
        $fresh = DB::transaction(function () use ($event) {
            $e = AuctionEvent::whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($e->status !== AuctionEventStatus::Draft) {
                return $e; // already published: idempotent
            }
            $e->status = AuctionEventStatus::Scheduled;
            $e->save();

            return $e;
        });

        // Each lot gets its turn in the closing order and its own clock.
        $fresh->auctions()
            ->where('status', AuctionStatus::Draft->value)
            ->orderBy('id')
            ->get()
            ->each(fn (Auction $a) => $this->start($a));

        return $fresh->refresh();
    }

    /** The sale day has arrived: the room is open. */
    public function openEvent(AuctionEvent $event): ?AuctionEvent
    {
        return DB::transaction(function () use ($event) {
            $e = AuctionEvent::whereKey($event->id)->lockForUpdate()->first();
            if (! $e || $e->status !== AuctionEventStatus::Scheduled || $e->starts_at === null || $e->starts_at->isFuture()) {
                return null;
            }
            $e->status = AuctionEventStatus::Live;
            $e->save();

            return $e;
        });
    }

    /** Every lot has fallen, so the sale is over. */
    public function closeEventIfDone(AuctionEvent $event): ?AuctionEvent
    {
        return DB::transaction(function () use ($event) {
            $e = AuctionEvent::whereKey($event->id)->lockForUpdate()->first();
            if (! $e || ! $e->status->isOpen()) {
                return null;
            }
            $stillRunning = $e->auctions()
                ->whereIn('status', [AuctionStatus::Draft->value, AuctionStatus::Scheduled->value, AuctionStatus::Live->value])
                ->exists();
            if ($stillRunning) {
                return null;
            }
            $e->status = AuctionEventStatus::Closed;
            $e->save();

            return $e;
        });
    }

    // ---- Buy Now --------------------------------------------------------------

    /**
     * Take the lot outright at the seller's price, without waiting for the
     * sale. Only while nobody has bid: once the room has spoken the price is
     * the room's, so Buy Now steps aside (the eBay rule).
     *
     * @throws AuctionRejected
     */
    public function buyNow(Auction $auction, User $buyer): Auction
    {
        $a = DB::transaction(function () use ($auction, $buyer) {
            $a = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();

            if ($a->status !== AuctionStatus::Live) {
                throw AuctionRejected::notLive();
            }
            if ($a->ends_at === null || $a->ends_at->lte(now())) {
                throw AuctionRejected::ended();
            }
            if ($a->seller_id === $buyer->id) {
                throw AuctionRejected::sellerCannotBid();
            }
            if ($a->buy_now_price === null) {
                throw AuctionRejected::noBuyNow();
            }
            // Re-read under the lock: a bid may have landed a moment ago.
            if ($a->bid_count > 0) {
                throw AuctionRejected::buyNowGone();
            }

            $a->current_price = $a->buy_now_price;
            $a->leading_bidder_id = $buyer->id;
            $a->bought_now_at = now();
            $a->closed_at = now();
            $this->markSold($a);
            $a->save();

            return $a;
        });

        $this->quietly(fn () => AuctionClosed::dispatch($a));
        $a->loadMissing(['listing', 'order', 'winner', 'seller']);
        $this->quietly(function () use ($a) {
            $a->winner?->notify(new AuctionBoughtNowNotification($a));
            $a->seller?->notify(new AuctionSoldNotification($a));
        });

        return $a;
    }

    // ---- Bidding ------------------------------------------------------------

    /**
     * Proxy bidding: the bidder names the most they will pay; the engine bids
     * the minimum needed to lead, answering challengers up to that ceiling.
     * Ties go to the earlier ceiling. Ceilings only ever go up.
     *
     * @throws AuctionRejected
     */
    public function placeBid(Auction $auction, User $bidder, int $max, bool $notify = true): BidOutcome
    {
        $outcome = DB::transaction(function () use ($auction, $bidder, $max): BidOutcome {
            $a = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();

            if ($a->status !== AuctionStatus::Live) {
                throw AuctionRejected::notLive();
            }
            if ($a->ends_at === null || $a->ends_at->lte(now())) {
                throw AuctionRejected::ended();
            }
            if ($a->seller_id === $bidder->id) {
                throw AuctionRejected::sellerCannotBid();
            }

            $me = AuctionBidder::query()
                ->where('auction_id', $a->id)
                ->where('user_id', $bidder->id)
                ->lockForUpdate()
                ->first();

            if ($me !== null && $max <= (int) $me->max_amount) {
                throw AuctionRejected::maxNotHigher((int) $me->max_amount);
            }

            $now = now();

            // The leader lifting their own ceiling: nothing visible changes.
            if ($me !== null && $a->leading_bidder_id === $bidder->id) {
                $me->forceFill(['max_amount' => $max, 'max_set_at' => $now])->save();

                return new BidOutcome($a, true, 'raised', null, false, null);
            }

            $minNext = $a->minNextBid();
            if ($max < $minNext) {
                throw AuctionRejected::tooLow($minNext);
            }

            if ($me === null) {
                $a->bidder_count++;
                $me = AuctionBidder::create([
                    'auction_id' => $a->id,
                    'user_id' => $bidder->id,
                    'alias_no' => $a->bidder_count,
                    'max_amount' => $max,
                    'max_set_at' => $now,
                ]);
            } else {
                $me->forceFill(['max_amount' => $max, 'max_set_at' => $now])->save();
            }

            $leader = $a->leading_bidder_id !== null
                ? AuctionBidder::query()->where('auction_id', $a->id)->where('user_id', $a->leading_bidder_id)->first()
                : null;

            $current = (int) ($a->current_price ?? 0);
            $rows = [];
            $previousLeaderId = null;
            $reason = 'leading';

            if ($leader === null) {
                // First bid: lands at the starting price, whatever the ceiling.
                $newPrice = (int) $a->starting_price;
                $rows[] = $this->row($me, $newPrice, BidKind::Bid);
                $a->leading_bidder_id = $bidder->id;
            } elseif ($max > (int) $leader->max_amount) {
                // Takes the lead. The old leader's proxy first fires up to its
                // ceiling, then the newcomer lands one increment above it (or
                // at their own max if that is lower).
                $leaderMax = (int) $leader->max_amount;
                if ($leaderMax > $current) {
                    $rows[] = $this->row($leader, $leaderMax, BidKind::Auto);
                }
                $newPrice = min($max, $leaderMax + Auction::incrementFor($leaderMax));
                $rows[] = $this->row($me, $newPrice, BidKind::Bid);
                $previousLeaderId = $leader->user_id;
                $a->leading_bidder_id = $bidder->id;
            } elseif ($max === (int) $leader->max_amount) {
                // Tie: the earlier ceiling keeps the lead.
                $newPrice = $max;
                $rows[] = $this->row($me, $max, BidKind::Bid);
                $rows[] = $this->row($leader, $max, BidKind::Auto);
                $reason = 'tie_lost';
            } else {
                // The leader's proxy answers one increment over the challenger
                // (capped at the leader's ceiling).
                $newPrice = min((int) $leader->max_amount, $max + Auction::incrementFor($max));
                $rows[] = $this->row($me, $max, BidKind::Bid);
                $rows[] = $this->row($leader, $newPrice, BidKind::Auto);
                $reason = 'outbid';
            }

            // Reserve jump: a ceiling that meets the hidden reserve lifts the
            // price straight to it, so "reserve met" is never a surprise later.
            $lead = $a->leading_bidder_id === $bidder->id ? $me : $leader;
            if ($a->reserve_price !== null
                && $newPrice < (int) $a->reserve_price
                && (int) $lead->max_amount >= (int) $a->reserve_price) {
                $newPrice = (int) $a->reserve_price;
                $rows[] = $this->row($lead, $newPrice, BidKind::Auto);
            }

            $lastBid = null;
            foreach ($rows as $row) {
                $lastBid = Bid::create($row + ['auction_id' => $a->id, 'created_at' => $now]);
            }

            $a->current_price = $newPrice;
            $a->bid_count += count($rows);

            // Anti-sniping: a late bid pushes the close out so others can answer.
            $window = (int) config('marketplace.auction.anti_snipe_minutes', 2);
            $extended = false;
            if ($a->ends_at->lte($now->copy()->addMinutes($window))) {
                $a->ends_at = $now->copy()->addMinutes($window);
                $a->extension_count++;
                $extended = true;
            }

            $a->save();

            return new BidOutcome($a, $reason === 'leading', $reason, $previousLeaderId, $extended, $lastBid);
        });

        if ($outcome->lastBid !== null) {
            if ($outcome->extended) {
                $this->scheduleClose($outcome->auction);
            }
            $this->quietly(fn () => BidPlaced::dispatch($outcome->auction, $outcome->lastBid, $outcome->extended));
            if ($notify && $outcome->previousLeaderId !== null) {
                $this->quietly(fn () => User::find($outcome->previousLeaderId)?->notify(new AuctionOutbidNotification($outcome->auction)));
            }
        }

        return $outcome;
    }

    /** @return array<string, mixed> */
    protected function row(AuctionBidder $bidder, int $amount, BidKind $kind): array
    {
        return [
            'bidder_id' => $bidder->user_id,
            'alias_no' => $bidder->alias_no,
            'amount' => $amount,
            'max_amount' => (int) $bidder->max_amount,
            'kind' => $kind->value,
        ];
    }

    // ---- Closing ------------------------------------------------------------

    /**
     * Close a live run whose time is up. Idempotent: a stale delayed job (the
     * close moved after an extension) or a second sweeper pass is a no-op.
     */
    public function close(int $auctionId): ?Auction
    {
        $a = DB::transaction(function () use ($auctionId) {
            $a = Auction::whereKey($auctionId)->lockForUpdate()->first();
            if (! $a || $a->status !== AuctionStatus::Live || $a->ends_at === null || $a->ends_at->isFuture()) {
                return null;
            }

            $a->closed_at = now();
            if ($a->leading_bidder_id === null) {
                $a->status = AuctionStatus::Unsold;
            } elseif (! $a->reserveMet()) {
                $a->status = AuctionStatus::ReserveNotMet;
                $a->reserve_decision_due_at = now()->addHours((int) config('marketplace.auction.reserve_decision_hours', 48));
            } else {
                $this->markSold($a);
            }
            $a->save();

            return $a;
        });

        if ($a) {
            $this->afterClose($a);
        }

        return $a;
    }

    /** The seller takes the top bid even though the reserve was not reached. */
    public function acceptReserve(Auction $auction): Auction
    {
        $a = DB::transaction(function () use ($auction) {
            $a = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();
            if ($a->status !== AuctionStatus::ReserveNotMet
                || $a->leading_bidder_id === null
                || ($a->reserve_decision_due_at !== null && $a->reserve_decision_due_at->isPast())) {
                throw AuctionRejected::wrongState();
            }
            $this->markSold($a);
            $a->save();

            return $a;
        });

        $this->soldNotifications($a);

        return $a;
    }

    /** The seller lets the lot go unsold rather than accept the top bid. */
    public function declineReserve(Auction $auction): Auction
    {
        $a = DB::transaction(function () use ($auction) {
            $a = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();
            if ($a->status !== AuctionStatus::ReserveNotMet) {
                throw AuctionRejected::wrongState();
            }
            $a->status = AuctionStatus::Unsold;
            $a->save();

            return $a;
        });

        $this->unsoldNotifications($a, notifyTopBidder: true);

        return $a;
    }

    /**
     * Withdraw a run. Sellers may only do this while nobody has bid (policy);
     * admins may pull any run that has not settled into an order.
     */
    public function cancel(Auction $auction, ?string $reason = null): Auction
    {
        $a = DB::transaction(function () use ($auction, $reason) {
            $a = Auction::whereKey($auction->id)->lockForUpdate()->firstOrFail();
            if (! in_array($a->status, [AuctionStatus::Draft, AuctionStatus::Scheduled, AuctionStatus::Live, AuctionStatus::ReserveNotMet], true)) {
                throw AuctionRejected::wrongState();
            }
            $a->status = AuctionStatus::Cancelled;
            $a->cancelled_at = now();
            $a->cancellation_reason = $reason;
            $a->closed_at ??= now();
            $a->save();

            return $a;
        });

        $this->quietly(fn () => AuctionClosed::dispatch($a));
        if ($a->bid_count > 0 || $a->watchers()->exists()) {
            $recipients = $this->audience($a, excludeLeader: false);
            $this->quietly(fn () => Notification::send($recipients, new AuctionCancelledNotification($a)));
        }

        return $a;
    }

    /**
     * Put an unsold / unpaid / cancelled lot up again. The listing is already
     * approved, so the new run starts straight away (or at the chosen time).
     *
     * @param  array{starting_price?: int, reserve_price?: int|null, duration_days?: int, scheduled_start_at?: string|null}  $params
     */
    public function relist(Auction $old, array $params = []): Auction
    {
        $new = DB::transaction(function () use ($old, $params) {
            $a = Auction::whereKey($old->id)->lockForUpdate()->firstOrFail();
            if (! $a->status->isRelistable()) {
                throw AuctionRejected::wrongState();
            }

            // This transaction commits before start() runs, so the cap has to
            // be checked here too: otherwise a refused start would strand a
            // draft in the one-active-run index slot and wedge the listing.
            $listing = Listing::whereKey($a->listing_id)->lockForUpdate()->firstOrFail();
            if ($listing->auctionRunsExhausted()) {
                throw AuctionRejected::runLimitReached(
                    (int) $listing->auction_runs_used,
                    $listing->auctionRunsAllowed(),
                );
            }

            // Two relists of the same lot at once both pass the check above;
            // without this the loser hits the unique index and 500s.
            $active = Auction::where('listing_id', $a->listing_id)
                ->whereIn('status', array_map(
                    fn (AuctionStatus $st) => $st->value,
                    array_filter(AuctionStatus::cases(), fn (AuctionStatus $st) => $st->isActive()),
                ))
                ->exists();
            if ($active) {
                throw AuctionRejected::wrongState();
            }

            return Auction::create([
                'listing_id' => $a->listing_id,
                'seller_id' => $a->seller_id,
                'status' => AuctionStatus::Draft->value,
                'starting_price' => $params['starting_price'] ?? (int) $a->starting_price,
                'reserve_price' => array_key_exists('reserve_price', $params) ? $params['reserve_price'] : $a->reserve_price,
                'duration_days' => $params['duration_days'] ?? $a->duration_days,
                'scheduled_start_at' => $params['scheduled_start_at'] ?? null,
            ]);
        });

        // A listing that was un-approved in the meantime waits for moderation.
        if ($new->listing?->approval_status === ApprovalStatus::Approved) {
            return $this->start($new);
        }

        return $new;
    }

    /** Sets the winner and creates the accepted order; the caller saves. */
    protected function markSold(Auction $a): void
    {
        $listing = $a->listing;
        $hammer = (float) $a->current_price;
        $qty = $listing && $listing->quantity_available !== null && (float) $listing->quantity_available > 0
            ? (float) $listing->quantity_available
            : 1.0;

        $order = Booking::create([
            'kind' => BookingKind::Order->value,
            'customer_id' => $a->leading_bidder_id,
            'provider_id' => $a->seller_id,
            'listing_id' => $a->listing_id,
            'category_id' => $listing?->category_id,
            'auction_id' => $a->id,
            'status' => BookingStatus::Accepted->value,
            'quantity' => $qty,
            'unit_price' => round($hammer / $qty, 2),
            'quoted_price' => $hammer,
            'agreed_price' => $hammer,
            'price_agreed_at' => now(),
            'delivery_method' => 'pickup',
            'currency' => $listing?->currency ?? 'AZN',
        ]);
        BookingConversation::ensure($order);

        $a->status = AuctionStatus::Sold;
        $a->winner_id = $a->leading_bidder_id;
        $a->hammer_price = $hammer;
        $a->payment_due_at = now()->addDays((int) config('marketplace.auction.payment_due_days', 3));
        $a->setRelation('order', $order);
    }

    protected function afterClose(Auction $a): void
    {
        $this->quietly(fn () => AuctionClosed::dispatch($a));

        match ($a->status) {
            AuctionStatus::Sold => $this->soldNotifications($a),
            AuctionStatus::Unsold => $this->unsoldNotifications($a, notifyTopBidder: false),
            AuctionStatus::ReserveNotMet => $this->quietly(function () use ($a) {
                $a->seller?->notify(new AuctionReserveNotMetNotification($a, 'seller'));
                $a->leadingBidder?->notify(new AuctionReserveNotMetNotification($a, 'bidder'));
            }),
            default => null,
        };
    }

    protected function soldNotifications(Auction $a): void
    {
        $a->loadMissing(['listing', 'order', 'winner', 'seller']);
        $this->quietly(function () use ($a) {
            $a->winner?->notify(new AuctionWonNotification($a));
            $a->seller?->notify(new AuctionSoldNotification($a));
            $losers = $this->bidderUsers($a)->reject(fn (User $u) => $u->id === $a->winner_id);
            if ($losers->isNotEmpty()) {
                Notification::send($losers, new AuctionLostNotification($a));
            }
        });
    }

    protected function unsoldNotifications(Auction $a, bool $notifyTopBidder): void
    {
        $this->quietly(function () use ($a, $notifyTopBidder) {
            $a->seller?->notify(new AuctionUnsoldNotification($a, 'seller'));
            if ($notifyTopBidder) {
                $a->leadingBidder?->notify(new AuctionUnsoldNotification($a, 'bidder'));
            }
        });
    }

    // ---- Sweeps (scheduled commands) ---------------------------------------

    /** Reserve decisions the seller never made lapse into "unsold". */
    public function sweepReserveDecisions(): int
    {
        $due = Auction::query()
            ->where('status', AuctionStatus::ReserveNotMet->value)
            ->whereNotNull('reserve_decision_due_at')
            ->where('reserve_decision_due_at', '<', now())
            ->get();

        foreach ($due as $auction) {
            $a = DB::transaction(function () use ($auction) {
                $a = Auction::whereKey($auction->id)->lockForUpdate()->first();
                if (! $a || $a->status !== AuctionStatus::ReserveNotMet) {
                    return null;
                }
                $a->status = AuctionStatus::Unsold;
                $a->save();

                return $a;
            });
            if ($a) {
                $this->unsoldNotifications($a, notifyTopBidder: true);
            }
        }

        return $due->count();
    }

    /** Won lots the winner never paid for: cancel the order, strike, free the lot. */
    public function sweepUnpaid(): int
    {
        $due = Auction::query()
            ->where('status', AuctionStatus::Sold->value)
            ->whereNotNull('payment_due_at')
            ->where('payment_due_at', '<', now())
            ->with(['order.payments'])
            ->get();

        $swept = 0;
        foreach ($due as $auction) {
            $order = $auction->order;
            if ($order && $order->isFunded()) {
                continue; // paid in time (the order flow takes it from here)
            }

            $a = DB::transaction(function () use ($auction, $order) {
                $a = Auction::whereKey($auction->id)->lockForUpdate()->first();
                if (! $a || $a->status !== AuctionStatus::Sold) {
                    return null;
                }

                if ($order && $order->status !== BookingStatus::Cancelled) {
                    $order->update([
                        'status' => BookingStatus::Cancelled->value,
                        'cancelled_at' => now(),
                        'cancellation_reason' => 'auction_unpaid',
                    ]);
                    foreach ($order->payments()->where('status', PaymentStatus::Held->value)->get() as $payment) {
                        $this->gateway->refund($payment);
                    }
                }

                $a->status = AuctionStatus::Unpaid;
                $a->save();
                if ($a->winner_id) {
                    User::whereKey($a->winner_id)->increment('auction_strikes');
                }

                return $a;
            });

            if ($a) {
                $swept++;
                $this->quietly(function () use ($a) {
                    $a->winner?->notify(new AuctionUnpaidNotification($a, 'winner'));
                    $a->seller?->notify(new AuctionUnpaidNotification($a, 'seller'));
                });
            }
        }

        return $swept;
    }

    /** One reminder to the winner shortly before the payment deadline. */
    public function remindPayment(): int
    {
        $hours = (int) config('marketplace.auction.payment_reminder_hours', 24);
        $due = Auction::query()
            ->where('status', AuctionStatus::Sold->value)
            ->whereNull('payment_reminder_sent_at')
            ->whereNotNull('payment_due_at')
            ->where('payment_due_at', '<=', now()->addHours($hours))
            ->where('payment_due_at', '>', now())
            ->with(['order.payments', 'winner', 'listing'])
            ->get();

        $sent = 0;
        foreach ($due as $a) {
            $a->forceFill(['payment_reminder_sent_at' => now()])->save();
            if ($a->order && $a->order->isFunded()) {
                continue;
            }
            $sent++;
            $this->quietly(fn () => $a->winner?->notify(new AuctionPaymentReminderNotification($a)));
        }

        return $sent;
    }

    /** Watchers and trailing bidders hear about a lot that is about to close. */
    public function notifyEndingSoon(): int
    {
        $minutes = (int) config('marketplace.auction.ending_soon_minutes', 60);
        $due = Auction::query()
            ->where('status', AuctionStatus::Live->value)
            ->whereNull('ending_soon_notified_at')
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now()->addMinutes($minutes))
            ->with('listing')
            ->get();

        $sent = 0;
        foreach ($due as $a) {
            $a->forceFill(['ending_soon_notified_at' => now()])->save();
            $recipients = $this->audience($a, excludeLeader: true);
            if ($recipients->isEmpty()) {
                continue;
            }
            $sent++;
            $this->quietly(fn () => Notification::send($recipients, new AuctionEndingSoonNotification($a)));
        }

        return $sent;
    }

    // ---- Helpers ------------------------------------------------------------

    /** @return \Illuminate\Support\Collection<int, User> */
    protected function bidderUsers(Auction $a)
    {
        return User::query()->whereIn('id', $a->bidders()->pluck('user_id'))->get();
    }

    /**
     * Everyone with a stake in a lot other than the seller: watchers plus
     * bidders, optionally minus the current leader (who needs no nudge).
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    protected function audience(Auction $a, bool $excludeLeader)
    {
        $ids = $a->watchers()->pluck('users.id')
            ->merge($a->bidders()->pluck('user_id'))
            ->unique()
            ->reject(fn ($id) => $id === $a->seller_id || ($excludeLeader && $id === $a->leading_bidder_id));

        return User::query()->whereIn('id', $ids)->get();
    }

    /** Side effects must never fail the request that caused them. */
    protected function quietly(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
