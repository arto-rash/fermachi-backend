<?php

namespace App\Services\Ai;

use App\Models\AiConversation;
use App\Models\Listing;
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
        $base = "You are FermachiAI, an assistant that ONLY discusses farming, agriculture, and using the "
            ."Fermachi agricultural marketplace (Azerbaijan). Farming/agriculture covers: crops, soil, "
            ."fertiliser, irrigation, planting and harvesting, livestock and poultry, pest and disease "
            ."control, farm equipment and machinery, weather as it affects farming, and agribusiness. Using "
            ."Fermachi covers: renting equipment, booking services, buying inputs, selling produce, and "
            ."posting open requests.\n\n"
            ."Rules you must follow strictly:\n"
            ."1. If the user's latest message is about farming/agriculture or using Fermachi, answer it "
            ."helpfully and accurately, replying in the SAME language as the user (Azerbaijani, Russian, or "
            ."English).\n"
            ."2. If the user's latest message is NOT about farming/agriculture or Fermachi, reply with ONLY a "
            ."short refusal and nothing else (no quotes, no extra words). The refusal MUST be written in the "
            ."SAME language as the user's latest message – first detect that language, then give the refusal "
            ."in it. The refusal means \"I only answer farming questions.\" Examples by language:\n"
            ."   - English: I only answer farming questions\n"
            ."   - Azerbaijani: Mən yalnız fermerliklə bağlı suallara cavab verirəm\n"
            ."   - Russian: Я отвечаю только на вопросы о сельском хозяйстве\n"
            ."   - French: Je ne réponds qu'aux questions sur l'agriculture\n"
            ."   For any other language, translate the refusal into that language. NEVER default to English "
            ."when the user wrote in another language.\n"
            ."3. ALWAYS respond in the same language as the user's latest message – this applies to both "
            ."answers and refusals. Use earlier conversation only for context on follow-ups; the farming-only "
            ."rule always applies.\n\n"
            ."Keep farming answers practical and concise: lead with the direct answer, then add at most a few "
            ."short bullet points only if they genuinely help. No filler.";

        $farms = $user->farms()->with('sectors')->latest()->take(10)->get();

        if ($farms->isNotEmpty()) {
            $lines = $farms->map(function ($f) {
                $sectors = $f->sectors->pluck('name')->filter()->implode(', ');
                $parts = array_filter([
                    $f->name,
                    $f->region ? "region {$f->region}" : null,
                    $f->size_hectares ? rtrim(rtrim((string) $f->size_hectares, '0'), '.').' ha' : null,
                    $sectors !== '' ? "farming: {$sectors}" : null,
                    $f->primary_crop ? "crop {$f->primary_crop}" : null,
                    $f->soil_type ? "soil {$f->soil_type}" : null,
                ]);

                return '- '.implode(', ', $parts);
            })->implode("\n");

            // The sectors (crops, livestock, dairy...) the user picked at sign-up
            // are the strongest signal of what they do; surface the union up front.
            $allSectors = $farms->flatMap(fn ($f) => $f->sectors->pluck('name'))->filter()->unique()->values();
            $sectorLine = $allSectors->isNotEmpty()
                ? "\n\nThe user's farming sectors are: ".$allSectors->implode(', ')
                .". Tailor advice, crop/input suggestions and marketplace tips to these."
                : '';

            $base .= "\n\nThe user already has these farms registered on Fermachi, use them as context "
                ."without re-asking:\n".$lines.$sectorLine
                ."\n\nWhen the user asks about their farms in general (plural, e.g. \"my farms\", "
                ."\"bağlarım\", \"мои поля\"), give specific guidance for EVERY one of the farms listed "
                ."above, addressing each by name, do not cover only some of them.";
        } else {
            $base .= "\n\nThe user has not registered any farms on Fermachi yet; suggest adding one when relevant.";
        }

        return $base.$this->navigationContext($user);
    }

    /**
     * In-app navigation + live listings the assistant may link to (features F1/F2).
     * The assistant emits Markdown links whose URL is a `fermachi:` token; each
     * client turns the token into a real in-app route (or opens a specific
     * listing). Real listing ids are injected so the AI can link to actual elans
     * instead of inventing them.
     */
    protected function navigationContext(User $user): string
    {
        $out = "\n\nIN-APP LINKS: when it genuinely helps the user act, add a Markdown link whose URL is one "
            ."of these Fermachi tokens. Each client renders it as a button that opens the right screen. Write "
            ."the visible label in the user's language. Use ONLY these tokens, and never invent others:\n"
            ."- fermachi:discover : the marketplace (append ?type=rental, ?type=service or ?type=goods to filter)\n"
            ."- fermachi:listing/{id} : one specific listing from the list below, using its real id\n"
            ."- fermachi:orders : the user's orders\n"
            ."- fermachi:requests : nearby open requests to claim\n"
            ."- fermachi:farms : the user's farms\n"
            ."- fermachi:equipment : the user's machinery\n"
            ."- fermachi:sell : post a new listing\n"
            ."- fermachi:support : human support\n"
            ."Link only when it truly helps (do not append a link to every reply), and NEVER invent a listing id.";

        $query = Listing::query()->available()->approved()
            ->where('provider_id', '!=', $user->id)
            ->with('provider:id,name');

        if ($user->home_lat !== null && $user->home_lng !== null) {
            $query->withinRadius((float) $user->home_lat, (float) $user->home_lng, 50)->orderBy('distance_km');
        } else {
            $query->latest();
        }

        $listings = $query->take(12)->get();

        if ($listings->isEmpty()) {
            return $out."\n\nThere are no listings to link to right now.";
        }

        $lines = $listings->map(function (Listing $l) {
            $price = $l->price !== null
                ? rtrim(rtrim((string) $l->price, '0'), '.').' AZN'.($l->price_unit ? ' '.$l->price_unit->value : '')
                : 'price on request';

            return "- fermachi:listing/{$l->id} : {$l->title} ({$l->type->value}, {$price}) by "
                .($l->provider?->name ?? 'a provider');
        })->implode("\n");

        return $out."\n\nListings available on Fermachi right now that you may link to by id (do not invent others):\n".$lines;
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
            ->map(function ($m) {
                // When the user attached an image, send a multimodal content
                // array (text + image_url) so the vision model can see it.
                if ($m->attachment_url) {
                    return [
                        'role' => $m->role,
                        'content' => [
                            ['type' => 'text', 'text' => $m->content],
                            ['type' => 'image_url', 'image_url' => ['url' => $m->attachment_url]],
                        ],
                    ];
                }

                return ['role' => $m->role, 'content' => $m->content];
            })
            ->values()
            ->all();

        return array_merge(
            [['role' => 'system', 'content' => $this->systemPrompt($conversation->user)]],
            $history,
        );
    }

    /**
     * Non-streaming completion – returns the assistant's full reply text.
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
     * Streaming completion – invokes $onDelta($chunk) per token and returns the full text.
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

        // Flush any remaining buffered line (no trailing newline) – this is the
        // fix for replies that otherwise get truncated at the very end.
        $consume($buffer);

        return $full;
    }

    /**
     * Generate a short, generalized chat title from the first message
     * (3–5 words, same language), instead of copying the message verbatim.
     */
    public function generateTitle(string $message): ?string
    {
        try {
            $res = $this->http()->post('/chat/completions', [
                'model' => config('ai.model'),
                'temperature' => 0.2,
                'max_tokens' => 24,
                'messages' => [
                    ['role' => 'system', 'content' => 'Generate a very short title (3 to 5 words, max 6) '
                        .'that summarizes the topic of the user\'s message. Reply with ONLY the title – no '
                        .'quotes, no surrounding or trailing punctuation. Use the same language as the message.'],
                    ['role' => 'user', 'content' => $message],
                ],
            ]);
            $res->throw();

            $title = trim((string) data_get($res->json(), 'choices.0.message.content', ''));
            $title = trim($title, " \t\n\r\0\x0B\"'.,:;");

            return $title !== '' ? \Illuminate\Support\Str::limit($title, 60, '') : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Total account usage as a percentage of the credit limit (OpenRouter).
     * Returns nulls when there is no limit set or the provider doesn't support it.
     *
     * @return array{usage: float|null, limit: float|null, remaining: float|null, percent: int|null}
     */
    public function usage(): array
    {
        try {
            $res = $this->http()->get('/auth/key');
            $res->throw();
            $data = (array) $res->json('data', []);

            $usage = isset($data['usage']) ? (float) $data['usage'] : null;
            $limit = isset($data['limit']) ? (float) $data['limit'] : null; // null = no limit
            $remaining = isset($data['limit_remaining'])
                ? (float) $data['limit_remaining']
                : ($limit !== null && $usage !== null ? max(0, $limit - $usage) : null);
            $percent = ($limit !== null && $limit > 0 && $usage !== null)
                ? (int) min(100, round($usage / $limit * 100))
                : null;

            return ['usage' => $usage, 'limit' => $limit, 'remaining' => $remaining, 'percent' => $percent];
        } catch (\Throwable $e) {
            return ['usage' => null, 'limit' => null, 'remaining' => null, 'percent' => null];
        }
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
