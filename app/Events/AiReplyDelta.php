<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * One streamed chunk of a FermachiAI reply, pushed to the user's private channel
 * while the GenerateAiReply job runs. ShouldBroadcastNow (not queued) because the
 * job is already off the request thread and chunks must arrive in order – a
 * queued broadcast lane could reorder them.
 */
class AiReplyDelta implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $userId,
        public int $conversationId,
        public string $content,
        // 'delta' = reply text; 'status' = the tool Köməkçi is running now
        // (content is its name), shown as "checking your jobs…".
        public string $type = 'delta',
    ) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'ai.reply.delta';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'type' => $this->type,
            'content' => $this->content,
        ];
    }
}
