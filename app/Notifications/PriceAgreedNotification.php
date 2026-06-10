<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the proposer when the other party accepts their price.
 */
class PriceAgreedNotification extends Notification
{
    use Queueable;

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
            'title' => 'Price agreed',
            'body' => "{$this->agreedBy->name} agreed to {$price} {$currency} for {$this->booking->reference}.",
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
            'price' => $price,
            'currency' => $currency,
        ];
    }
}
