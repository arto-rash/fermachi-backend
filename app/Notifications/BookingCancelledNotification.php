<?php

namespace App\Notifications;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the provider/operator when the customer cancels a booking.
 */
class BookingCancelledNotification extends Notification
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
        return [
            'type' => 'booking_cancelled',
            'title' => 'Booking cancelled',
            'body' => "{$this->booking->reference} was cancelled by the customer."
                .($this->booking->cancellation_reason ? " Reason: {$this->booking->cancellation_reason}" : ''),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
        ];
    }
}
