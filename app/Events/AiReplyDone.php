<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Terminal event of a FermachiAI reply stream: the assistant message is saved
 * (message_id) and the chat may have a fresh title. `error` is set when the model
 * was unavailable so the client can show a retry instead of a half reply. Sent on
 * the same channel as the deltas, immediately after the last one.
 */
class AiReplyDone implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $userId,
        public int $conversationId,
        public ?int $messageId = null,
        public ?string $title = null,
        public ?string $error = null,
    ) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'ai.reply.done';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'type' => $this->error !== null ? 'error' : 'done',
            'message_id' => $this->messageId,
            'title' => $this->title,
            'error' => $this->error,
        ];
    }
}
