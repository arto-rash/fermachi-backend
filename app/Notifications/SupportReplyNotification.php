<?php

namespace App\Notifications;

use App\Models\SupportMessage;
use App\Models\SupportThread;
use Illuminate\Support\Str;

/**
 * Sent to the member when support (an admin) replies to their thread.
 */
class SupportReplyNotification extends BaseNotification
{
    public function __construct(public SupportThread $thread, public SupportMessage $message) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'support_reply',
            'title' => $this->lang('support_reply.title', $notifiable),
            'body' => $this->lang('support_reply.body', $notifiable, ['snippet' => Str::limit($this->message->body, 60)]),
            'support_thread_id' => $this->thread->id,
        ];
    }
}
