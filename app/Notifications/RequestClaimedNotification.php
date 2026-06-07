<?php

namespace App\Notifications;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the customer when a provider/operator claims their open request.
 */
class RequestClaimedNotification extends Notification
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
            'type' => 'request_claimed',
            'title' => 'Your request was accepted',
            'body' => $provider
                ? "{$provider} accepted your request. You can chat now."
                : 'A provider accepted your request. You can chat now.',
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
        ];
    }
}
