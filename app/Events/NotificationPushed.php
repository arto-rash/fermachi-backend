<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A database notification was just created for a user – pushed live to their
 * channel so the bell badge + list update instantly (no polling needed).
 * ShouldBroadcast → queued onto the fast `broadcasts` lane; the unread count is
 * resolved on the worker so nothing runs in the request.
 */
class NotificationPushed implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $queue = 'broadcasts';

    /**
     * @param  array<string, mixed>  $data
     * @param  int|null  $unreadCount  resolved lazily at broadcast time when null,
     *                                 so callers never run the COUNT in-request.
     */
    public function __construct(
        public int $userId,
        public array $data,
        public ?int $unreadCount = null,
    ) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'data' => $this->data,
            'unread_count' => $this->unreadCount
                ?? User::find($this->userId)?->unreadNotifications()->count()
                ?? 0,
        ];
    }
}
