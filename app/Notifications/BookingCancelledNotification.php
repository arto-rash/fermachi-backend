<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\LocalizesNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the provider/operator when the customer cancels a booking.
 */
class BookingCancelledNotification extends Notification
{
    use LocalizesNotification, Queueable;

    public function __construct(public Booking $booking) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $fee = $this->booking->cancellation_fee !== null ? (float) $this->booking->cancellation_fee : null;

        return [
            'type' => 'booking_cancelled',
            'title' => $this->lang('booking_cancelled.title', $notifiable),
            'body' => $fee !== null && $fee > 0
                ? $this->lang('booking_cancelled.body_with_fee', $notifiable, [
                    'reference' => $this->booking->reference,
                    'fee' => $fee,
                    'currency' => $this->booking->currency ?? 'AZN',
                ])
                : $this->lang('booking_cancelled.body', $notifiable, ['reference' => $this->booking->reference]),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
        ];
    }
}
