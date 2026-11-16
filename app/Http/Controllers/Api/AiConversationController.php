<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Resources\AiConversationResource;
use App\Jobs\GenerateAiReply;
use App\Models\AiConversation;
use App\Services\Ai\AiPlan;
use App\Services\Ai\AiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;

/**
 * @group FermachiAI
 *
 * The in-app AI assistant. Each user can keep several saved chats; the assistant
 * is given a brief summary of the user's farms as context.
 */
class AiConversationController extends Controller
{
    use Paginates;

    public function __construct(protected AiService $ai) {}

    /**
     * Total AI credit usage as a percentage (for the usage bar in the UI).
     */
    public function usage(Request $request): JsonResponse
    {
        return response()->json($this->ai->usage());
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $conversations = $request->user()->aiConversations()
            ->withCount('messages')
            ->orderByRaw('COALESCE(last_message_at, created_at) DESC')
            ->paginate($this->perPage($request, 50));

        return AiConversationResource::collection($conversations);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:120'],
        ]);

        $conversation = $request->user()->aiConversations()->create([
            'title' => $data['title'] ?? null,
        ]);

        return AiConversationResource::make($conversation->loadCount('messages'))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, AiConversation $conversation): AiConversationResource
    {
        $this->authorizeOwner($request, $conversation);

        return AiConversationResource::make($conversation->load('messages'));
    }

    public function destroy(Request $request, AiConversation $conversation): JsonResponse
    {
        $this->authorizeOwner($request, $conversation);
        $conversation->delete();

        return response()->json(null, 204);
    }

    /**
     * Accept a user message and kick off the assistant reply. The model call is
     * deferred to the GenerateAiReply job (the `ai` queue); the reply streams back
     * over the user's private channel as `ai.reply.delta` chunks then
     * `ai.reply.done`. Returns 202 immediately instead of blocking 10-30s.
     */
    public function messages(Request $request, AiConversation $conversation): JsonResponse
    {
        $this->authorizeOwner($request, $conversation);

        $data = $request->validate([
            'content' => ['required', 'string', 'max:4000'],
            // Optional image the farmer attaches to ask about (a public upload URL).
            'attachment_url' => ['nullable', 'url', 'max:2048'],
        ]);

        // Köməkçi needs the free week or Pro (402: the client shows the Pro
        // screen). A daily cap guards the model bill against one account.
        $user = $request->user();
        abort_if(app(AiPlan::class)->access($user) === 'none', 402, __('messages.ai_pro_required'));
        if ($user->aiMessagesToday() >= (int) config('ai.daily_cap', 50)) {
            abort(429, __('messages.ai_daily_limit'));
        }

        // Is this the first message? If so, the job auto-titles the chat.
        $isFirst = $conversation->messages()->count() === 0;

        $conversation->messages()->create([
            'role' => 'user',
            'content' => $data['content'],
            'attachment_url' => $data['attachment_url'] ?? null,
        ]);
        $conversation->forceFill([
            // Fallback title shown until the job generates a short one.
            'title' => $conversation->title ?: Str::limit(trim($data['content']), 60, '…'),
            'last_message_at' => now(),
        ])->save();

        GenerateAiReply::dispatch($conversation->id, $isFirst, $data['content']);

        return response()->json([
            'conversation' => AiConversationResource::make($conversation->fresh()->loadCount('messages')),
        ], 202);
    }

    /**
     * Hold-to-talk: a short WAV voice note becomes text, which the client
     * sends as a normal message. The audio is not stored.
     */
    public function transcribe(Request $request): JsonResponse
    {
        $request->validate([
            // ~60 s of 16 kHz mono 16-bit WAV is about 1.9 MB.
            'audio' => ['required', 'file', 'max:3072', 'mimetypes:audio/wav,audio/x-wav,audio/wave,audio/vnd.wave'],
            // What the browser heard live, to be corrected against the audio.
            'hint' => ['nullable', 'string', 'max:1000'],
        ]);
        $user = $request->user();
        abort_if(app(AiPlan::class)->access($user) === 'none', 402, __('messages.ai_pro_required'));
        $key = 'ai-transcribe:'.$user->id.':'.now()->toDateString();
        if ((int) Cache::get($key, 0) >= (int) config('ai.transcribe_daily_cap', 60)) {
            abort(429, __('messages.ai_daily_limit'));
        }
        Cache::put($key, (int) Cache::get($key, 0) + 1, now()->endOfDay());

        try {
            $text = $this->ai->transcribe((string) file_get_contents($request->file('audio')->getRealPath()), $request->input('hint'));
        } catch (\Throwable $e) {
            report($e);
            abort(503, __('messages.ai_voice_failed'));
        }

        return response()->json(['text' => $text]);
    }

    protected function authorizeOwner(Request $request, AiConversation $conversation): void
    {
        abort_unless($conversation->user_id === $request->user()->id, 403);
    }
}
