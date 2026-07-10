<?php

namespace App\Notifications;

use App\Models\SupportThread;

/**
 * Sent to the member when an admin resolves their support thread, prompting a
 * rating.
 */
class SupportResolvedNotification extends BaseNotification
{
    public function __construct(public SupportThread $thread) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'support_resolved',
            'title' => $this->lang('support_resolved.title', $notifiable),
            'body' => $this->lang('support_resolved.body', $notifiable),
            'support_thread_id' => $this->thread->id,
        ];
    }
}
