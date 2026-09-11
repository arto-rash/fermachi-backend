<?php

namespace App\Notifications;

use App\Models\Auction;

/**
 * Sent to a buyer who took a lot outright at the Buy Now price instead of
 * waiting for the sale. The order is already waiting for them.
 */
class AuctionBoughtNowNotification extends BaseNotification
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
        $price = $a->hammer_price ?? $a->current_price;

        return [
            'type' => 'auction_bought_now',
            'title' => $this->lang('auction_bought_now.title', $notifiable),
            'body' => $this->lang('auction_bought_now.body', $notifiable, [
                'title' => $title,
                'price' => $price !== null ? (float) $price : null,
                'currency' => $a->listing?->currency ?? 'AZN',
                'days' => (int) config('marketplace.auction.payment_due_days', 3),
            ]),
            'auction_id' => $a->id,
            'listing_id' => $a->listing_id,
            'listing_title' => $title,
            'price' => $price !== null ? (float) $price : null,
            'currency' => $a->listing?->currency ?? 'AZN',
            'booking_id' => $a->order?->id,
        ];
    }
}
