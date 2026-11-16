<?php

namespace App\Services\Ai;

use App\Actions\Bookings\CancelBooking;
use App\Actions\TractorJobs\CreateTractorJob;
use App\Models\AiConversation;

/**
 * One Köməkçi reply: the model talks, calls tools, sees their results and
 * talks again, at most `ai.agent_max_rounds` times. Text streams through
 * $onDelta as it arrives; $onStatus gets the tool name (and its arguments) while a tool runs.
 * Tool calls and results live only inside this reply; what is saved is the
 * text the user saw plus the cards (AiMessage meta).
 */
class Agent
{
    public function __construct(
        private readonly AiService $ai,
        private readonly CreateTractorJob $create,
        private readonly CancelBooking $cancel,
    ) {}

    /** @return array{text: string, cards: list<array<string, mixed>>} */
    public function run(AiConversation $conversation, callable $onDelta, ?callable $onStatus = null): array
    {
        $tools = new AgentTools($conversation->user, $this->create, $this->cancel);
        $messages = $this->ai->buildMessages($conversation);
        $definitions = AgentTools::definitions();
        $rounds = max(1, (int) config('ai.agent_max_rounds', 4));
        $text = '';

        for ($round = 1; $round <= $rounds; $round++) {
            // The last round gets no tools, so it must answer in words.
            $offer = $round < $rounds ? $definitions : null;
            $res = $this->ai->streamMessages($messages, function (string $d) use (&$text, $onDelta) {
                $text .= $d;
                $onDelta($d);
            }, $offer);

            if ($res['tool_calls'] === []) {
                break;
            }

            $messages[] = [
                'role' => 'assistant',
                'content' => $res['text'] !== '' ? $res['text'] : null,
                'tool_calls' => array_map(fn ($c) => [
                    'id' => $c['id'],
                    'type' => 'function',
                    'function' => ['name' => $c['name'], 'arguments' => $c['arguments'] !== '' ? $c['arguments'] : '{}'],
                ], $res['tool_calls']),
            ];
            foreach ($res['tool_calls'] as $call) {
                $args = json_decode($call['arguments'] ?: '{}', true);
                if ($onStatus) {
                    $onStatus($call['name'], is_array($args) ? $args : []);
                }
                $result = is_array($args) ? $tools->call($call['name'], $args) : ['error' => 'bad_arguments'];
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call['id'],
                    'content' => json_encode($result, JSON_UNESCAPED_UNICODE),
                ];
            }
            if ($text !== '' && ! str_ends_with($text, "\n")) {
                // Keep text from successive rounds apart.
                $text .= "\n\n";
                $onDelta("\n\n");
            }
        }

        return ['text' => trim($text), 'cards' => $tools->cards];
    }
}
