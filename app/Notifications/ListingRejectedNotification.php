<?php

namespace App\Notifications;

use App\Models\Listing;
use App\Notifications\Concerns\LocalizesNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the seller when an admin rejects their listing, with the reason so they
 * can fix and resubmit.
 */
class ListingRejectedNotification extends Notification
{
    use LocalizesNotification, Queueable;

    public function __construct(public Listing $listing) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $reason = $this->listing->rejection_reason;

        return [
            'type' => 'listing_rejected',
            'title' => $this->lang('listing_rejected.title', $notifiable),
            'body' => $reason
                ? $this->lang('listing_rejected.body_with_reason', $notifiable, ['title' => $this->listing->title, 'reason' => $reason])
                : $this->lang('listing_rejected.body', $notifiable, ['title' => $this->listing->title]),
            'listing_id' => $this->listing->id,
            'listing_title' => $this->listing->title,
            'reason' => $reason,
        ];
    }
}
