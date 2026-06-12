<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\LocalizesNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the customer when the provider accepts their booking.
 */
class BookingAcceptedNotification extends Notification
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
        return [
            'type' => 'booking_accepted',
            'title' => $this->lang('booking_accepted.title', $notifiable),
            'body' => $this->lang('booking_accepted.body', $notifiable, ['reference' => $this->booking->reference]),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
        ];
    }
}
