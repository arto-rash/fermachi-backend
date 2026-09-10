<?php

namespace App\Notifications;

use App\Models\Auction;

/**
 * Sent to the winner: the lot is theirs, the order awaits payment.
 */
class AuctionWonNotification extends BaseNotification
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
            'type' => 'auction_won',
            'title' => $this->lang('auction_won.title', $notifiable),
            'body' => $this->lang('auction_won.body', $notifiable, ['title' => $title, 'price' => $price, 'currency' => $a->listing?->currency ?? 'AZN', 'days' => (int) config('marketplace.auction.payment_due_days', 3)]),
            'auction_id' => $a->id,
            'listing_id' => $a->listing_id,
            'listing_title' => $title,
            'price' => $price !== null ? (float) $price : null,
            'currency' => $a->listing?->currency ?? 'AZN',
            'booking_id' => $a->order?->id,
        ];
    }
}
