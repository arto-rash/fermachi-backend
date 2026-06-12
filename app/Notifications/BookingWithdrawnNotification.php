<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\LocalizesNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the customer when the provider backs out of an accepted job.
 */
class BookingWithdrawnNotification extends Notification
{
    use LocalizesNotification, Queueable;

    public function __construct(public Booking $booking, public bool $reopened) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $key = $this->reopened ? 'booking_withdrawn.body_reopened' : 'booking_withdrawn.body';

        return [
            'type' => 'booking_withdrawn',
            'title' => $this->lang('booking_withdrawn.title', $notifiable),
            'body' => $this->lang($key, $notifiable, ['reference' => $this->booking->reference]),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
        ];
    }
}
