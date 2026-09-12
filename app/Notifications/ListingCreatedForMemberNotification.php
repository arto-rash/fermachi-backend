<?php

namespace App\Notifications;

use App\Models\Listing;

/**
 * Sent to a member when staff posted a listing under their name.
 *
 * They never submitted anything, so "your listing was approved" would read as
 * nonsense. Their name is now on a public listing with a commission behind it,
 * which they are entitled to hear about the moment it happens.
 */
class ListingCreatedForMemberNotification extends BaseNotification
{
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
            'type' => 'listing_created_for_member',
            'title' => $this->lang('listing_created_for_member.title', $notifiable),
            'body' => $this->lang('listing_created_for_member.body', $notifiable, ['title' => $this->listing->title]),
            'listing_id' => $this->listing->id,
            'listing_title' => $this->listing->title,
        ];
    }
}
