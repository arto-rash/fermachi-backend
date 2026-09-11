<?php

namespace App\Policies;

use App\Enums\AuctionStatus;
use App\Models\Auction;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may do what to an auction run. Bidding is the one ability an admin does
 * not get by fiat (admins browse; they never trade), which is why `before`
 * steps aside for it.
 */
class AuctionPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        if ($ability === 'bid') {
            return null;
        }

        return $user->isAdmin() ? true : null;
    }

    /** Drafts await moderation and are the seller's (and the admin's) alone. */
    public function view(?User $user, Auction $auction): bool
    {
        return $auction->status->isPublic()
            || ($user !== null && ($user->id === $auction->seller_id || $user->isAdmin()));
    }

    /**
     * Who may bid at all. Whether a particular bid is acceptable right now
     * (live, before the close, above the minimum) is the engine's call, so
     * that those refusals carry a machine-readable code instead of a bare 403.
     */
    public function bid(User $user, Auction $auction): Response
    {
        if ($user->isAdmin()) {
            return Response::deny('Admins cannot bid.');
        }

        if ($user->id === $auction->seller_id) {
            return Response::deny(__('messages.seller_cannot_bid'));
        }

        if (! $user->is_active || $user->suspended_at !== null) {
            return Response::deny('This account cannot bid.');
        }

        // A bid commits real money on a machine, so the auction section wants
        // a legally recognised identity behind it, not just a confirmed phone.
        if (! $user->hasSimaIdentity()) {
            return Response::deny(__('messages.sima_required'));
        }

        return Response::allow();
    }

    /** Taking a lot outright is a purchase, so it asks exactly what a bid does. */
    public function buyNow(User $user, Auction $auction): Response
    {
        return $this->bid($user, $auction);
    }

    public function watch(User $user, Auction $auction): bool
    {
        return $user->id !== $auction->seller_id && $auction->status->isPublic();
    }

    /** A seller may pull a lot only while nobody has bid on it. */
    public function cancel(User $user, Auction $auction): Response
    {
        if ($user->id !== $auction->seller_id) {
            return Response::deny('Only the seller can cancel this auction.');
        }

        if ($auction->bid_count > 0) {
            return Response::deny(__('messages.auction_has_bids'));
        }

        if (! $auction->status->isOpen()) {
            return Response::deny(__('messages.auction_wrong_state'));
        }

        return Response::allow();
    }

    /** Accept (or decline) the top bid after a close under the reserve. */
    public function acceptReserve(User $user, Auction $auction): Response
    {
        if ($user->id !== $auction->seller_id) {
            return Response::deny('Only the seller can decide on the reserve.');
        }

        if ($auction->status !== AuctionStatus::ReserveNotMet) {
            return Response::deny(__('messages.auction_wrong_state'));
        }

        if ($auction->reserve_decision_due_at !== null && $auction->reserve_decision_due_at->isPast()) {
            return Response::deny('The decision window has closed.');
        }

        return Response::allow();
    }

    public function relist(User $user, Auction $auction): Response
    {
        if ($user->id !== $auction->seller_id) {
            return Response::deny('Only the seller can relist this lot.');
        }

        if (! $auction->status->isRelistable()) {
            return Response::deny(__('messages.auction_wrong_state'));
        }

        return Response::allow();
    }
}
