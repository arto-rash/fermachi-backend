<?php

namespace App\Jobs;

use App\Events\AiReplyDelta;
use App\Events\AiReplyDone;
use App\Models\AiConversation;
use App\Models\AiAction;
use App\Services\Ai\Agent;
use App\Services\Ai\AiService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Generates a FermachiAI reply off the request thread. The model call (10-30s)
 * used to block POST /messages; now the controller returns 202 immediately and
 * this job streams the answer to the user's private channel as ai.reply.delta
 * chunks, then ai.reply.done. Runs on the isolated `ai` lane so a slow model
 * never starves chat/notification broadcasts.
 */
class GenerateAiReply implements ShouldQueue
{
    use Queueable;

    /** External model call; retry once, but never let it run forever. */
    public $tries = 2;

    public $timeout = 150;

    /** Flush a streamed chunk once the buffer reaches this many chars, so the
     * client sees smooth output without one broadcast per token. */
    private const FLUSH_CHARS = 60;

    public function __construct(
        public int $conversationId,
        public bool $isFirst,
        public string $firstMessage,
    ) {
        $this->onQueue('ai');
    }

    public function handle(AiService $ai, Agent $agent): void
    {
        $conversation = AiConversation::find($this->conversationId);

        if (! $conversation) {
            return;
        }

        $userId = $conversation->user_id;
        $buffer = '';
        $streamed = '';
        $cards = [];

        $onDelta = function (string $delta) use (&$buffer, &$streamed, $userId, $conversation) {
            $streamed .= $delta;
            $buffer .= $delta;

            if (mb_strlen($buffer) >= self::FLUSH_CHARS) {
                broadcast(new AiReplyDelta($userId, $conversation->id, $buffer));
                $buffer = '';
            }
        };

        try {
            if (config('ai.agent_enabled')) {
                $res = $agent->run($conversation, $onDelta, function (string $tool) use (&$buffer, $userId, $conversation) {
                    if ($buffer !== '') {
                        broadcast(new AiReplyDelta($userId, $conversation->id, $buffer));
                        $buffer = '';
                    }
                    broadcast(new AiReplyDelta($userId, $conversation->id, $tool, 'status'));
                });
                $streamed = $res['text'];
                $cards = $res['cards'];
            } else {
                $ai->stream($conversation, $onDelta);
            }

            if ($buffer !== '') {
                broadcast(new AiReplyDelta($userId, $conversation->id, $buffer));
            }

            $this->finish($ai, $conversation, $userId, $streamed, null, $cards);
        } catch (\Throwable $e) {
            report($e);

            if ($buffer !== '') {
                broadcast(new AiReplyDelta($userId, $conversation->id, $buffer));
            }

            $this->finish($ai, $conversation, $userId, $streamed, 'unavailable', $cards);
        }
    }

    /**
     * Persist the assistant reply (if any), auto-title the first exchange, and
     * close the stream with ai.reply.done.
     */
    private function finish(AiService $ai, AiConversation $conversation, int $userId, string $text, ?string $error, array $cards = []): void
    {
        $messageId = null;

        if ($text !== '' || $cards !== []) {
            $messageId = $conversation->messages()->create([
                'role' => 'assistant',
                'content' => $text,
                'meta' => $cards !== [] ? ['cards' => $cards] : null,
            ])->id;
            $conversation->update(['last_message_at' => now()]);
            $ids = array_values(array_filter(array_column($cards, 'action_id')));
            if ($ids !== []) {
                AiAction::whereIn('id', $ids)->update(['ai_message_id' => $messageId]);
            }
        }

        if ($error === null && $this->isFirst) {
            $title = $ai->generateTitle($this->firstMessage);
            if ($title) {
                $conversation->update(['title' => $title]);
            }
        }

        broadcast(new AiReplyDone(
            userId: $userId,
            conversationId: $conversation->id,
            messageId: $messageId,
            title: $conversation->fresh()?->title,
            error: $error,
        ));
    }
}
