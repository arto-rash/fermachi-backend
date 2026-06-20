<?php

namespace App\Notifications;

use App\Models\SupportMessage;
use App\Models\SupportThread;
use App\Notifications\Concerns\LocalizesNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Sent to admins when a member writes to support.
 */
class SupportMessageNotification extends Notification
{
    use LocalizesNotification, Queueable;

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
            'type' => 'support_message',
            'title' => $this->lang('support_message.title', $notifiable),
            'body' => $this->lang('support_message.body', $notifiable, [
                'name' => $this->thread->user?->name ?? '',
                'snippet' => Str::limit($this->message->body, 60),
            ]),
            'support_thread_id' => $this->thread->id,
        ];
    }
}
