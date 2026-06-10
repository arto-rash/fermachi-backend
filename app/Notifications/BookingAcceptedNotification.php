<?php

namespace App\Notifications;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the customer when the provider accepts their booking.
 */
class BookingAcceptedNotification extends Notification
{
    use Queueable;

    public function __construct(public Booking $booking) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $provider = $this->booking->provider?->name;

        return [
            'type' => 'booking_accepted',
            'title' => 'Booking accepted',
            'body' => ($provider ? "{$provider} accepted" : 'Your booking was accepted')
                .($provider ? " {$this->booking->reference}" : '')
                .($this->booking->hasAgreedPrice() ? '.' : '. Agree on the price to continue.'),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
        ];
    }
}
