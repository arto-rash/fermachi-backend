<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Models\User;

/**
 * Sent to the counterparty when someone proposes (or counter-proposes) a price.
 */
class PriceProposedNotification extends BaseNotification
{
    public function __construct(public Booking $booking, public User $proposer) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $price = (float) $this->booking->quoted_price;
        $currency = $this->booking->currency ?? 'AZN';

        return [
            'type' => 'price_proposed',
            'title' => $this->lang('price_proposed.title', $notifiable),
            'body' => $this->lang('price_proposed.body', $notifiable, [
                'reference' => $this->booking->reference,
                'price' => $price,
                'currency' => $currency,
            ]),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
            'price' => $price,
            'currency' => $currency,
        ];
    }
}
