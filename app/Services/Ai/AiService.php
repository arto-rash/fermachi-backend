<?php

namespace App\Services\Ai;

use App\Models\AiConversation;
use App\Models\User;
use Illuminate\Support\Facades\Http;

class AiService
{
    /**
     * System prompt for FermachiAI, with the user's farms injected as context
     * so the assistant already knows their plots without re-asking.
     */
    public function systemPrompt(User $user): string
    {
        $base = 'You are FermachiAI, a helpful assistant for farmers on the Fermachi agricultural '
            .'marketplace (Azerbaijan). You help with farming and agriculture — crops, soil, fertiliser, '
            .'irrigation, planting and harvesting, livestock, pests and disease, machinery, weather, and '
            .'agribusiness — and with using Fermachi to rent equipment, book services, buy inputs, sell '
            .'produce, and post open requests. Reply in the same language as the user (Azerbaijani, Russian, '
            .'or English). Keep answers practical and concise: lead with the direct answer, then add at most '
            .'a few short bullet points only if they genuinely help. Politely decline requests that are '
            .'clearly unrelated to farming or the marketplace.';

        $farms = $user->farms()->latest()->take(10)->get();

        if ($farms->isNotEmpty()) {
            $lines = $farms->map(function ($f) {
                $parts = array_filter([
                    $f->name,
                    $f->region ? "region {$f->region}" : null,
                    $f->size_hectares ? rtrim(rtrim((string) $f->size_hectares, '0'), '.').' ha' : null,
                    $f->primary_crop ? "crop {$f->primary_crop}" : null,
                    $f->soil_type ? "soil {$f->soil_type}" : null,
                ]);

                return '- '.implode(', ', $parts);
            })->implode("\n");

            $base .= "\n\nThe user already has these farms registered on Fermachi — use them as context "
                ."without re-asking:\n".$lines;
        } else {
            $base .= "\n\nThe user has not registered any farms on Fermachi yet; suggest adding one when relevant.";
        }

        return $base;
    }

    /**
     * Build the chat payload: system prompt + the recent message history.
     *
     * @return array<int, array{role: string, content: string}>
     */
    public function buildMessages(AiConversation $conversation): array
    {
        $history = $conversation->messages()->get()
            ->slice(-1 * (int) config('ai.history_limit', 20))
            ->map(fn ($m) => ['role' => $m->role, 'content' => $m->content])
            ->values()
            ->all();

        return array_merge(
            [['role' => 'system', 'content' => $this->systemPrompt($conversation->user)]],
            $history,
        );
    }

    /**
     * Non-streaming completion — returns the assistant's full reply text.
     */
    public function complete(AiConversation $conversation): string
    {
        $res = $this->http()->post('/chat/completions', [
            'model' => config('ai.model'),
            'temperature' => config('ai.temperature'),
            'max_tokens' => config('ai.max_tokens'),
            'messages' => $this->buildMessages($conversation),
        ]);

        $res->throw();

        return (string) data_get($res->json(), 'choices.0.message.content', '');
    }

    /**
     * Streaming completion — invokes $onDelta($chunk) per token and returns the full text.
     * Properly flushes the trailing SSE buffer so the reply never cuts off (the bug in the demo).
     */
    public function stream(AiConversation $conversation, callable $onDelta): string
    {
        $response = $this->http()
            ->withOptions(['stream' => true])
            ->post('/chat/completions', [
                'model' => config('ai.model'),
                'temperature' => config('ai.temperature'),
                'max_tokens' => config('ai.max_tokens'),
                'stream' => true,
                'messages' => $this->buildMessages($conversation),
            ]);

        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $full = '';

        $consume = function (string $line) use (&$full, $onDelta): bool {
            $line = trim($line);
            if ($line === '' || ! str_starts_with($line, 'data:')) {
                return false;
            }
            $data = trim(substr($line, 5));
            if ($data === '[DONE]') {
                return true; // stop
            }
            $delta = data_get(json_decode($data, true), 'choices.0.delta.content');
            if ($delta !== null && $delta !== '') {
                $full .= $delta;
                $onDelta($delta);
            }

            return false;
        };

        while (! $body->eof()) {
            $buffer .= $body->read(2048);
            while (($nl = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $nl);
                $buffer = substr($buffer, $nl + 1);
                if ($consume($line)) {
                    return $full;
                }
            }
        }

        // Flush any remaining buffered line (no trailing newline) — this is the
        // fix for replies that otherwise get truncated at the very end.
        $consume($buffer);

        return $full;
    }

    protected function http(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('ai.base_url'), '/'))
            ->timeout(120)
            ->withToken((string) config('ai.api_key'))
            ->withHeaders([
                'HTTP-Referer' => (string) config('ai.referer'),
                'X-Title' => (string) config('ai.title'),
            ]);
    }
}
