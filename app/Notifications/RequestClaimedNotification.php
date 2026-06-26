<?php

namespace App\Notifications;

use App\Models\Booking;

/**
 * Sent to the customer when a provider/operator claims their open request.
 */
class RequestClaimedNotification extends BaseNotification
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
            'type' => 'request_claimed',
            'title' => $this->lang('request_claimed.title', $notifiable),
            'body' => $this->lang('request_claimed.body', $notifiable, ['reference' => $this->booking->reference]),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
        ];
    }
}
