<?php

namespace App\Notifications;

use App\Models\Listing;

/**
 * Sent to the seller when an admin removes one or more photos from their listing,
 * with the reason, so they know why and can re-upload acceptable images.
 */
class ListingPhotosRemovedNotification extends BaseNotification
{
    public function __construct(public Listing $listing, public int $count, public string $reason) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'listing_photos_removed',
            'title' => $this->lang('listing_photos_removed.title', $notifiable),
            'body' => $this->lang('listing_photos_removed.body', $notifiable, [
                'title' => $this->listing->title,
                'count' => $this->count,
                'reason' => $this->reason,
            ]),
            'listing_id' => $this->listing->id,
            'listing_title' => $this->listing->title,
            'reason' => $this->reason,
        ];
    }
}
