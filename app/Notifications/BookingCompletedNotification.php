<?php

namespace App\Notifications;

use App\Models\Booking;
use App\Notifications\Concerns\LocalizesNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the customer when the provider marks the work/order complete.
 */
class BookingCompletedNotification extends Notification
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
        $price = $this->booking->final_price !== null ? (float) $this->booking->final_price : null;
        $currency = $this->booking->currency ?? 'AZN';

        return [
            'type' => 'booking_completed',
            'title' => $this->lang('booking_completed.title', $notifiable),
            'body' => $price !== null
                ? $this->lang('booking_completed.body', $notifiable, [
                    'reference' => $this->booking->reference,
                    'price' => $price,
                    'currency' => $currency,
                ])
                : $this->lang('booking_completed.body_no_price', $notifiable, ['reference' => $this->booking->reference]),
            'booking_id' => $this->booking->id,
            'reference' => $this->booking->reference,
            'price' => $price,
            'currency' => $currency,
        ];
    }
}
