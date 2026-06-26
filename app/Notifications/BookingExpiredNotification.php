<?php

namespace App\Notifications;

use App\Models\Booking;

/**
 * Sent to the customer when their pending request passed its scheduled time
 * without being accepted and was auto-cancelled.
 */
class BookingExpiredNotification extends BaseNotification
{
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
            'type' => 'booking_expired',
            'title' => $this->lang('booking_expired.title', $notifiable),
            'body' => $this->lang('booking_expired.body', $notifiable, ['reference' => $this->booking->reference]),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
        ];
    }
}
