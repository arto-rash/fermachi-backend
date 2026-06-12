<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\LocalizesNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to nearby providers/operators when a customer posts an open request.
 */
class NearbyRequestNotification extends Notification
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
        $category = $this->booking->category?->name;

        return [
            'type' => 'open_request',
            'title' => $this->lang('open_request.title', $notifiable),
            'body' => $category
                ? $this->lang('open_request.body', $notifiable, ['category' => $category])
                : $this->lang('open_request.body_generic', $notifiable),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
            'category' => $category,
        ];
    }
}
