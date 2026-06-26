<?php

namespace App\Events;

use App\Http\Resources\MessageResource;
use App\Models\Message;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Broadcast a new chat message in real time. Pushed on the conversation's
 * channel (open chat updates) and each participant's user channel (so the
 * unread badge updates even when they're not on the thread).
 *
 * ShouldBroadcast → queued onto the fast `broadcasts` lane so the send request
 * returns immediately; delivery is a sub-second worker hop. A Reverb outage
 * surfaces as a failed job, never a failed request (clients fall back to polling).
 */
class MessageSent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $queue = 'broadcasts';

    public function __construct(public Message $message) {}

    /** @return array<int, Channel> */
    public function broadcastOn(): array
    {
        // The model is rehydrated on the worker; make sure the relations the
        // channels + payload need are present.
        $this->message->loadMissing('sender', 'conversation.participants');

        $channels = [new PrivateChannel('conversation.'.$this->message->conversation_id)];

        foreach ($this->message->conversation->participants as $participant) {
            if ($participant->id !== $this->message->sender_id) {
                $channels[] = new PrivateChannel('App.Models.User.'.$participant->id);
            }
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        $this->message->loadMissing('sender');

        return [
            'conversation_id' => $this->message->conversation_id,
            'message' => (new MessageResource($this->message))->resolve(),
        ];
    }
}
