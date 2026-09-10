<?php

namespace App\Notifications;

use App\Models\Auction;

/**
 * The winner never paid: the order is cancelled and the seller may relist.
 */
class AuctionUnpaidNotification extends BaseNotification
{
    public function __construct(public Auction $auction, public string $role = 'winner') {}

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
            'type' => 'auction_unpaid',
            'title' => $this->lang('auction_unpaid.title', $notifiable),
            'body' => $this->lang($this->role === 'seller' ? 'auction_unpaid.body_seller' : 'auction_unpaid.body', $notifiable, ['title' => $title]),
            'auction_id' => $a->id,
            'listing_id' => $a->listing_id,
            'listing_title' => $title,
            'price' => $price !== null ? (float) $price : null,
            'currency' => $a->listing?->currency ?? 'AZN',
            'booking_id' => $a->order?->id,
        ];
    }
}
