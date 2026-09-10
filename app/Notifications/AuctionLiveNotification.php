<?php

namespace App\Notifications;

use App\Models\Auction;

/**
 * Sent to the seller the moment their lot goes live (replaces the plain listing-approved note).
 */
class AuctionLiveNotification extends BaseNotification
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
            'type' => 'auction_live',
            'title' => $this->lang('auction_live.title', $notifiable),
            'body' => $this->lang('auction_live.body', $notifiable, ['title' => $title, 'ends_at' => $a->ends_at?->timezone(config('marketplace.stats_timezone', 'Asia/Baku'))->format('d.m.Y H:i') ?? '']),
            'auction_id' => $a->id,
            'listing_id' => $a->listing_id,
            'listing_title' => $title,
            'price' => $price !== null ? (float) $price : null,
            'currency' => $a->listing?->currency ?? 'AZN',
        ];
    }
}
