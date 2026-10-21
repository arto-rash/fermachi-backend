<?php

namespace App\Services\Ai;

use App\Models\AiConversation;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Support\Cities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class AiService
{
    /**
     * System prompt for FermachiAI, with the user's farms injected as context
     * so the assistant already knows their plots without re-asking.
     *
     * @param  string|null  $topic  The user's latest message, used to pull
     *                              topic-matched listings into context.
     */
    public function systemPrompt(User $user, ?string $topic = null): string
    {
        $market = (bool) config('marketplace.market_enabled');
        $base = 'You are FermachiAI, an assistant that ONLY discusses farming, agriculture, and using the '
            .'Fermachi '.($market ? 'agricultural marketplace' : 'tractor-sharing app').' (Azerbaijan). Farming/agriculture covers: crops, soil, '
            .'fertiliser, irrigation, planting and harvesting, livestock and poultry, pest and disease '
            .'control, farm equipment and machinery, weather as it affects farming, and agribusiness. Using '
            .($market
                ? 'Fermachi covers: renting equipment, booking services, buying inputs, selling produce, and '
                    .'posting open requests.'
                // MARKET (disabled): what Fermachi is while the marketplace is off.
                : 'Fermachi covers: a farmer ordering tractor work (ploughing, cultivating, sowing, spraying...) '
                    .'from nearby tractor owners, owners offering their tractors, and drivers taking jobs. '
                    .'Fermachi does not sell products or list items for sale.')
            ."\n\n"
            ."Rules you must follow strictly:\n"
            ."1. If the user's latest message is about farming/agriculture or using Fermachi, answer it "
            .'helpfully and accurately, replying in the SAME language as the user (Azerbaijani, Russian, or '
            ."English).\n"
            ."2. If the user's latest message is NOT about farming/agriculture or Fermachi, reply with ONLY a "
            .'short refusal and nothing else (no quotes, no extra words). The refusal MUST be written in the '
            ."SAME language as the user's latest message – first detect that language, then give the refusal "
            ."in it. The refusal means \"I only answer farming questions.\" Examples by language:\n"
            ."   - English: I only answer farming questions\n"
            ."   - Azerbaijani: Mən yalnız fermerliklə bağlı suallara cavab verirəm\n"
            ."   - Russian: Я отвечаю только на вопросы о сельском хозяйстве\n"
            ."   - French: Je ne réponds qu'aux questions sur l'agriculture\n"
            .'   For any other language, translate the refusal into that language. NEVER default to English '
            ."when the user wrote in another language.\n"
            ."3. ALWAYS respond in the same language as the user's latest message – this applies to both "
            .'answers and refusals. Use earlier conversation only for context on follow-ups; the farming-only '
            ."rule always applies.\n\n"
            .'Keep farming answers practical and concise: lead with the direct answer, then add at most a few '
            ."short bullet points only if they genuinely help. No filler.\n\n"
            ."HOW TO ADVISE (very important):\n"
            .'- Assume the farmer knows NOTHING about agronomy, products or terminology. Never answer with '
            .'generic advice like "use a nitrogen fertiliser" – say exactly WHAT to buy and HOW to use it: '
            .'the product type AND well-known brand examples (e.g. for wheat top-dressing: ammonium nitrate '
            .'34% N, brands like Gübrətaj/SOCAR carbamide; for tomato blight: mancozeb or copper oxychloride, '
            .'e.g. Dithane M-45, Cuproxat), the dose per hectare or per 10 l of water, the timing, and one '
            ."sentence of why. If a detail depends on something you don't know (soil test, growth stage), say "
            ."which detail and give the most common default anyway.\n"
            .'- Ground agronomic recommendations (varieties, doses, spray calendars, planting windows) in the '
            .'published guidance of Turkish agricultural faculties and institutes – Ankara, Ege, Çukurova and '
            ."Atatürk university ziraat faculties and TAGEM – because Turkey's climate and crops closely match "
            ."Azerbaijan's, and their extension material is the best-fitting body of knowledge available. When "
            ."useful, mention the institution so the farmer knows the advice has a source.\n"
            .($market
                ? '- After recommending any product, machine or service, check the CURRENT LISTINGS section below: '
                    .'if a listing matches what you recommended (read titles AND descriptions – sellers often name the '
                    .'brand only in the description), link it directly with its fermachi:listing/{id} token so the '
                    .'farmer can buy or rent it in the app. If nothing matches, link fermachi:discover with the '
                    .'fitting ?type filter instead. Never claim a product is on Fermachi unless it is in the list.'
                // MARKET (disabled): tractor work is the one thing to point at.
                : '- When your advice involves field work a tractor does (ploughing, cultivating, harrowing, '
                    .'sowing, spraying, fertiliser spreading), add a link to fermachi:tractor/new so the farmer can '
                    .'order it from a nearby tractor owner. Products (seed, fertiliser, chemicals) are bought outside '
                    .'Fermachi: name them, never claim they are sold on Fermachi.');

        $farms = $user->farms()->with('sectors')->latest()->take(10)->get();

        if ($farms->isNotEmpty()) {
            $lines = $farms->map(function ($f) {
                $sectors = $f->sectors->pluck('name')->filter()->implode(', ');
                $parts = array_filter([
                    $f->name,
                    $f->region ? 'region '.(Cities::name($f->region, 'az') ?? $f->region) : null,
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
                .'. Tailor advice, crop/input suggestions'.($market ? ' and marketplace tips' : '').' to these.'
                : '';

            $base .= "\n\nThe user already has these farms registered on Fermachi, use them as context "
                ."without re-asking:\n".$lines.$sectorLine
                ."\n\nWhen the user asks about their farms in general (plural, e.g. \"my farms\", "
                .'"bağlarım", "мои поля"), give specific guidance for EVERY one of the farms listed '
                .'above, addressing each by name, do not cover only some of them.';
        } else {
            $base .= "\n\nThe user has not registered any farms on Fermachi yet; suggest adding one when relevant.";
        }

        return $base.$this->navigationContext($user, $topic);
    }

    /**
     * In-app navigation + live listings the assistant may link to (features F1/F2).
     * The assistant emits Markdown links whose URL is a `fermachi:` token; each
     * client turns the token into a real in-app route (or opens a specific
     * listing). Real listing ids are injected so the AI can link to actual elans
     * instead of inventing them.
     *
     * Two pools are injected: the nearest available listings (browsing context)
     * and, when a topic is given, listings whose title OR description matches it
     * - sellers routinely put the brand and specs only in the description, and
     * the whole point is recommending a concrete product the farmer can tap.
     */
    protected function navigationContext(User $user, ?string $topic = null): string
    {
        // MARKET (disabled): with the marketplace off there are no listings to
        // link, only tractor and account screens.
        if (! config('marketplace.market_enabled')) {
            return "\n\nIN-APP LINKS: when it genuinely helps the user act, add a Markdown link whose URL is one "
            .'of these Fermachi tokens. Each client renders it as a button that opens the right screen. Write '
            ."the visible label in the user's language. Use ONLY these tokens, and never invent others:\n"
            ."- fermachi:tractor/new : order tractor work (ploughing, sowing, spraying...)\n"
            ."- fermachi:orders : the user's tractor jobs\n"
            ."- fermachi:farms : the user's farms\n"
            ."- fermachi:equipment : the user's tractors\n"
            ."- fermachi:weather : the forecast for the user's farm\n"
            ."- fermachi:support : human support\n"
            .'Link only when it truly helps (do not append a link to every reply).';
        }

        $out = "\n\nIN-APP LINKS: when it genuinely helps the user act, add a Markdown link whose URL is one "
            .'of these Fermachi tokens. Each client renders it as a button that opens the right screen. Write '
            ."the visible label in the user's language. Use ONLY these tokens, and never invent others:\n"
            ."- fermachi:discover : the marketplace (append ?type=rental, ?type=service or ?type=goods to filter)\n"
            ."- fermachi:listing/{id} : one specific listing from the list below, using its real id\n"
            ."- fermachi:orders : the user's orders\n"
            ."- fermachi:requests : nearby open requests to claim\n"
            ."- fermachi:farms : the user's farms\n"
            ."- fermachi:equipment : the user's machinery\n"
            ."- fermachi:sell : post a new listing\n"
            ."- fermachi:support : human support\n"
            .'Link only when it truly helps (do not append a link to every reply), and NEVER invent a listing id.';

        $out .= $this->taxonomyContext();

        $nearby = Listing::query()->available()->approved()->fixedPrice()
            ->where(fn ($q) => $this->notOwnedBy($q, $user))
            ->with(['provider:id,name', 'category.parent.parent']);

        if ($user->home_lat !== null && $user->home_lng !== null) {
            $nearby->withinRadius((float) $user->home_lat, (float) $user->home_lng, 50)->orderBy('distance_km');
        } else {
            $nearby->latest();
        }

        $listings = $nearby->take(12)->get();

        // Topic search across the WHOLE marketplace, not just nearby: goods ship,
        // and a matching fertilizer 200 km away beats no link at all.
        foreach ($this->topicTerms($topic) as $term) {
            $matches = Listing::query()->available()->approved()->fixedPrice()
                ->where(fn ($q) => $this->notOwnedBy($q, $user))
                ->whereNotIn('id', $listings->pluck('id'))
                ->where(fn ($q) => $q
                    ->where('title', 'ilike', "%{$term}%")
                    ->orWhere('description', 'ilike', "%{$term}%"))
                ->with(['provider:id,name', 'category.parent.parent'])
                ->latest()
                ->take(4)
                ->get();
            $listings = $listings->concat($matches);
            if ($listings->count() >= 24) {
                break;
            }
        }

        if ($listings->isEmpty()) {
            return $out."\n\nThere are no listings to link to right now.";
        }

        $lines = $listings->map(function (Listing $l) {
            $price = $l->price !== null
                ? rtrim(rtrim((string) $l->price, '0'), '.').' AZN'.($l->price_unit ? ' '.$l->price_unit->value : '')
                : 'price on request';
            // The description is where sellers put the brand and specs; a short
            // slice is enough for the model to judge a match.
            $desc = $l->description
                ? ' - '.Str::limit(preg_replace('/\s+/', ' ', $l->description), 90)
                : '';
            // The breadcrumb tells the model WHAT the product is even when the
            // title doesn't ("Premium məhsul" under Gübrə > Kaliumlu).
            $path = $l->category ? implode(' > ', $l->category->pathNames()) : $l->type->value;

            return "- fermachi:listing/{$l->id} : {$l->title} ({$path}, {$price}) by "
                .($l->provider?->name ?? 'a provider').$desc;
        })->implode("\n");

        return $out."\n\nCURRENT LISTINGS on Fermachi you may link to by id (do not invent others):\n".$lines;
    }

    /**
     * Everything except the user's own listings.
     *
     * Not simply `provider_id != id`: imported listings have no provider, and
     * in SQL `null != 5` is null rather than true, so that comparison silently
     * drops the entire partner catalogue and leaves the assistant with only our
     * own handful of rows to suggest.
     */
    private function notOwnedBy(Builder $query, User $user): Builder
    {
        return $query->whereNull('provider_id')->orWhere('provider_id', '!=', $user->id);
    }

    /**
     * The marketplace's category tree, compact ("Gübrə > Kaliumlu gübrələr:
     * Kalium sulfat, ..."), so the assistant names the exact shelf a product
     * lives on and its advice matches how the app is organised. Goods only:
     * that is where the taxonomy is deep and where product advice lands.
     */
    protected function taxonomyContext(): string
    {
        $roots = Category::query()->active()->whereNull('parent_id')->ofType('goods')
            ->with(['children' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order'),
                'children.children' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')])
            ->orderBy('name')->get();

        if ($roots->isEmpty()) {
            return '';
        }

        $lines = $roots->flatMap(function (Category $root) {
            if ($root->children->isEmpty()) {
                return ["- {$root->name}"];
            }

            return $root->children->map(function (Category $mid) use ($root) {
                $leaves = $mid->children->pluck('name')->implode(', ');

                return "- {$root->name} > {$mid->name}".($leaves !== '' ? ": {$leaves}" : '');
            });
        })->implode("\n");

        return "\n\nPRODUCT CATEGORIES on Fermachi (category > subcategory: products). Use these exact names "
            ."when telling the user where to look or sell, and mention the product's category path when "
            ."recommending one:\n".$lines;
    }

    /**
     * Significant search terms from the user's message: words long enough to
     * mean something, a handful at most. Deliberately dumb - the model does the
     * real relevance judgement from the injected lines; this only has to cast a
     * wide-enough net over title + description.
     *
     * @return list<string>
     */
    protected function topicTerms(?string $topic): array
    {
        if ($topic === null || trim($topic) === '') {
            return [];
        }

        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\-]{3,}/u', mb_strtolower($topic), $m);

        return collect($m[0] ?? [])
            ->unique()
            // Longest first: "azotlu gübrə" should try "azotlu"/"gübrə" before
            // short filler that happens to pass the length bar.
            ->sortByDesc(fn ($w) => mb_strlen($w))
            ->take(6)
            ->values()
            ->all();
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

        // The latest user text steers which listings get injected as context
        // (search by title + description), so "hansı gübrə lazımdır?" surfaces
        // actual fertilizer elans the reply can link to.
        $lastUserText = null;
        foreach (array_reverse($history) as $m) {
            if ($m['role'] === 'user') {
                $lastUserText = is_array($m['content']) ? ($m['content'][0]['text'] ?? null) : $m['content'];
                break;
            }
        }

        return array_merge(
            [['role' => 'system', 'content' => $this->systemPrompt($conversation->user, $lastUserText)]],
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

            return $title !== '' ? Str::limit($title, 60, '') : null;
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

    protected function http(): PendingRequest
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
