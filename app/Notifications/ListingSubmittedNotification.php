<?php

namespace App\Notifications;

use App\Models\Listing;
use App\Notifications\Concerns\LocalizesNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to every admin when a listing is submitted (created or edited) and is
 * awaiting moderation.
 */
class ListingSubmittedNotification extends Notification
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
        return [
            'type' => 'listing_submitted',
            'title' => $this->lang('listing_submitted.title', $notifiable),
            'body' => $this->lang('listing_submitted.body', $notifiable, [
                'title' => $this->listing->title,
                'provider' => $this->listing->provider?->name ?? '',
            ]),
            'listing_id' => $this->listing->id,
            'listing_title' => $this->listing->title,
        ];
    }
}
