<?php

namespace App\Notifications;

use App\Models\Auction;

/**
 * Sent to every other bidder once a lot sells.
 */
class AuctionLostNotification extends BaseNotification
{
    public function __construct(public Auction $auction) {}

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
            'type' => 'auction_lost',
            'title' => $this->lang('auction_lost.title', $notifiable),
            'body' => $this->lang('auction_lost.body', $notifiable, ['title' => $title]),
            'auction_id' => $a->id,
            'listing_id' => $a->listing_id,
            'listing_title' => $title,
            'price' => $price !== null ? (float) $price : null,
            'currency' => $a->listing?->currency ?? 'AZN',
        ];
    }
}
