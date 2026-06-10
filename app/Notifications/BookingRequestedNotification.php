<?php

namespace App\Notifications;

use App\Models\Booking;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the provider when a customer books one of their listings directly.
 */
class BookingRequestedNotification extends Notification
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
        $customer = $this->booking->customer?->name;
        $listing = $this->booking->listing?->title;

        return [
            'type' => 'booking_requested',
            'title' => 'New booking request',
            'body' => trim(($customer ? "{$customer} " : 'Someone ')
                .'wants to book'.($listing ? ": {$listing}" : ' your listing').'.'),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
        ];
    }
}
