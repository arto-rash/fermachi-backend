<?php

namespace App\Notifications;

use App\Models\Auction;

/**
 * The lot closed under its reserve: the seller may still accept the top bid, and the top bidder waits.
 */
class AuctionReserveNotMetNotification extends BaseNotification
{
    public function __construct(public Auction $auction, public string $role = 'seller') {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $a = $this->auction;
        $title = $a->listing?->title ?? '';
        $price = $a->hammer_price ?? $a->current_price ?? $a->starting_price;

        return [
            'type' => 'auction_reserve_not_met',
            'title' => $this->lang('auction_reserve_not_met.title', $notifiable),
            'body' => $this->lang($this->role === 'bidder' ? 'auction_reserve_not_met.body_bidder' : 'auction_reserve_not_met.body', $notifiable, ['title' => $title, 'price' => $price, 'currency' => $a->listing?->currency ?? 'AZN', 'hours' => (int) config('marketplace.auction.reserve_decision_hours', 48)]),
            'auction_id' => $a->id,
            'listing_id' => $a->listing_id,
            'listing_title' => $title,
            'price' => $price !== null ? (float) $price : null,
            'currency' => $a->listing?->currency ?? 'AZN',
        ];
    }
}
