<?php

namespace App\Notifications;

use App\Models\Auction;

/**
 * The lot did not sell (no bids, or the seller passed on a below-reserve bid).
 */
class AuctionUnsoldNotification extends BaseNotification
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
            'type' => 'auction_unsold',
            'title' => $this->lang('auction_unsold.title', $notifiable),
            'body' => $this->lang($this->role === 'bidder' ? 'auction_unsold.body_bidder' : 'auction_unsold.body', $notifiable, ['title' => $title]),
            'auction_id' => $a->id,
            'listing_id' => $a->listing_id,
            'listing_title' => $title,
            'price' => $price !== null ? (float) $price : null,
            'currency' => $a->listing?->currency ?? 'AZN',
        ];
    }
}
