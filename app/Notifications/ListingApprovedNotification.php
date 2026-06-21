<?php

namespace App\Notifications;

use App\Models\Listing;
use App\Notifications\Concerns\LocalizesNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the seller when an admin approves their listing (now public).
 */
class ListingApprovedNotification extends Notification
{
    use LocalizesNotification, Queueable;

    public function __construct(public Listing $listing, public ?string $note = null) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'listing_approved',
            'title' => $this->lang('listing_approved.title', $notifiable),
            'body' => $this->note
                ? $this->lang('listing_approved.body_with_note', $notifiable, ['title' => $this->listing->title, 'note' => $this->note])
                : $this->lang('listing_approved.body', $notifiable, ['title' => $this->listing->title]),
            'listing_id' => $this->listing->id,
            'listing_title' => $this->listing->title,
            'note' => $this->note,
        ];
    }
}
