<?php

namespace App\Notifications;

use App\Models\Auction;

/**
 * One nudge to the winner before the payment deadline.
 */
class AuctionPaymentReminderNotification extends BaseNotification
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
            'type' => 'auction_payment_reminder',
            'title' => $this->lang('auction_payment_reminder.title', $notifiable),
            'body' => $this->lang('auction_payment_reminder.body', $notifiable, ['title' => $title, 'hours' => (int) config('marketplace.auction.payment_reminder_hours', 24)]),
            'auction_id' => $a->id,
            'listing_id' => $a->listing_id,
            'listing_title' => $title,
            'price' => $price !== null ? (float) $price : null,
            'currency' => $a->listing?->currency ?? 'AZN',
            'booking_id' => $a->order?->id,
        ];
    }
}
