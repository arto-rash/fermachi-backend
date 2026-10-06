<?php

namespace App\Http\Resources;

use App\Enums\AuctionStatus;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One auction run as the clients see it. Everything public is safe for a
 * guest; the viewer-only block appears for a signed-in member (their own
 * ceiling, alias, whether they lead), and the reserve value only ever reaches
 * the seller or an admin. `server_time` lets clients correct their clock.
 */
class AuctionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $a = $this->resource;
        $viewer = $request->user('sanctum');
        $isAdmin = $viewer?->isAdmin() ?? false;
        $isSeller = $viewer !== null && $viewer->id === $a->seller_id;
        $isWinner = $viewer !== null && $a->winner_id !== null && $viewer->id === $a->winner_id;
        $me = $a->bidderFor($viewer);

        $canBid = $viewer !== null && ! $isAdmin && ! $isSeller
            && $viewer->is_active && $viewer->suspended_at === null && $a->isLive();
        // Bidding is gated on a SIMA identity, so clients can prompt for it
        // rather than letting someone type a bid they cannot place.
        $needsSima = $viewer !== null && ! $isAdmin && ! $isSeller && ! $viewer->hasSimaIdentity();
        $canCancel = ($isSeller && $a->bid_count === 0 && $a->status->isOpen())
            || ($isAdmin && in_array($a->status, [AuctionStatus::Draft, AuctionStatus::Scheduled, AuctionStatus::Live, AuctionStatus::ReserveNotMet], true));
        // Admins act for the house account (and for a seller who cannot), so
        // they get the same two buttons. Without this a Fermachi lot sitting at
        // reserve-not-met runs its 48h clock out with nobody able to accept.
        $canDecide = ($isSeller || $isAdmin) && $a->status === AuctionStatus::ReserveNotMet
            && ($a->reserve_decision_due_at === null || $a->reserve_decision_due_at->isFuture());
        $listing = $a->relationLoaded('listing') ? $a->listing : null;
        $runsExhausted = $listing !== null && $listing->auctionRunsExhausted();
        $canRelist = ($isSeller || $isAdmin) && $a->status->isRelistable() && ! $runsExhausted;

        return [
            'id' => $a->id,
            'status' => $a->status?->value,
            // Admin lists only: why the work inbox flagged this run.
            'attention_reason' => $this->when($a->attention_reason !== null, fn () => $a->attention_reason),
            'currency' => $a->relationLoaded('listing') ? ($a->listing?->currency ?? 'AZN') : 'AZN',
            'listing_id' => $a->listing_id,
            'listing' => ListingResource::make($this->whenLoaded('listing')),
            'seller_id' => $a->seller_id,
            // The sale this lot belongs to, and its turn in the closing order.
            'event_id' => $a->event_id,
            'event' => AuctionEventResource::make($this->whenLoaded('event')),
            'lot_number' => $a->lot_number,
            'starting_price' => (float) $a->starting_price,
            'current_price' => $a->current_price !== null ? (float) $a->current_price : null,
            'min_next_bid' => $a->minNextBid(),
            'increment' => $a->bidIncrement(),
            'bid_count' => $a->bid_count,
            'bidder_count' => $a->bidder_count,
            // Take it outright instead of waiting for the sale, while nobody
            // has bid. The price is public; whether it is still on offer is
            // `can_buy_now`.
            'buy_now_price' => $a->buy_now_price !== null ? (float) $a->buy_now_price : null,
            'can_buy_now' => $a->canBuyNow(),
            'bought_now_at' => $a->bought_now_at?->toIso8601String(),
            'has_reserve' => $a->hasReserve(),
            // Null when there is no reserve, so clients can hide the badge.
            'reserve_met' => $a->hasReserve() ? $a->reserveMet() : null,
            'duration_days' => $a->duration_days,
            'scheduled_start_at' => $a->scheduled_start_at?->toIso8601String(),
            'starts_at' => $a->starts_at?->toIso8601String(),
            'ends_at' => $a->ends_at?->toIso8601String(),
            'original_ends_at' => $a->original_ends_at?->toIso8601String(),
            'extension_count' => $a->extension_count,
            'is_extended' => $a->isExtended(),
            'seconds_left' => $a->secondsLeft(),
            'closed_at' => $a->closed_at?->toIso8601String(),
            'reserve_decision_due_at' => $a->reserve_decision_due_at?->toIso8601String(),
            'payment_due_at' => $a->payment_due_at?->toIso8601String(),
            'leading_alias_no' => $a->aliasOf($a->leading_bidder_id),
            'winner_alias_no' => $a->aliasOf($a->winner_id),
            'hammer_price' => $a->hammer_price !== null ? (float) $a->hammer_price : null,
            'watchers_count' => $a->watchers_count ?? null,
            'server_time' => now()->toIso8601String(),

            // ---- viewer-only ----
            'my_alias_no' => $this->when($viewer !== null, fn () => $me?->alias_no),
            'my_max_bid' => $this->when($viewer !== null, fn () => $me !== null ? (float) $me->max_amount : null),
            'am_leading' => $this->when($viewer !== null, fn () => $a->leading_bidder_id !== null && $a->leading_bidder_id === $viewer->id),
            'i_won' => $this->when($viewer !== null, fn () => $isWinner),
            // Set by withExists('watchers as viewer_watching') on the query; null when not asked.
            'is_watching' => $this->when($viewer !== null, fn () => isset($a->viewer_watching) ? (bool) $a->viewer_watching : null),
            'is_seller' => $this->when($viewer !== null, fn () => $isSeller),
            'can_bid' => $this->when($viewer !== null, fn () => $canBid && ! $needsSima),
            'needs_sima' => $this->when($viewer !== null, fn () => $needsSima),
            'can_buy_now_now' => $this->when($viewer !== null, fn () => $canBid && ! $needsSima && $a->canBuyNow()),
            'can_cancel' => $this->when($viewer !== null, fn () => $canCancel),
            'can_accept_reserve' => $this->when($viewer !== null, fn () => $canDecide),
            'can_relist' => $this->when($viewer !== null, fn () => $canRelist),

            // ---- seller / admin only ----
            'reserve_price' => $this->when($isSeller || $isAdmin, fn () => $a->reserve_price !== null ? (float) $a->reserve_price : null),
            // Which attempt this is, and how many the lot has. Kept off the
            // public payload: a twice-unsold lot is usually a price story, not
            // a machine story, and publishing it would only push sellers to
            // abandon the listing and re-post it to reset the count.
            'run_no' => $this->when($isSeller || $isAdmin, fn () => $a->run_no),
            'runs_used' => $this->when($isSeller || $isAdmin, fn () => $listing !== null ? (int) $listing->auction_runs_used : null),
            'runs_allowed' => $this->when($isSeller || $isAdmin, fn () => $listing?->auctionRunsAllowed()),

            // ---- seller / winner / admin only ----
            'order' => $this->when(
                ($isSeller || $isWinner || $isAdmin) && $a->relationLoaded('order'),
                fn () => $a->order ? [
                    'id' => $a->order->id,
                    'reference' => $a->order->reference,
                    'status' => $a->order->status?->value,
                    'is_funded' => $a->order->relationLoaded('payments')
                        ? $a->order->payments->contains(fn ($p) => in_array($p->status, [PaymentStatus::Held, PaymentStatus::Completed], true))
                        : null,
                    'is_completed' => $a->order->status === BookingStatus::Completed,
                ] : null,
            ),
        ];
    }
}
