<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Models\User;

/**
 * Sent to the proposer when the other party accepts their price.
 */
class PriceAgreedNotification extends BaseNotification
{
    public function __construct(public Booking $booking, public User $agreedBy) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $price = (float) $this->booking->agreed_price;
        $currency = $this->booking->currency ?? 'AZN';

        return [
            'type' => 'price_agreed',
            'title' => $this->lang('price_agreed.title', $notifiable),
            'body' => $this->lang('price_agreed.body', $notifiable, [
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
