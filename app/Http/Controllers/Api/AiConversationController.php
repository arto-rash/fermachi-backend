<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Resources\AiConversationResource;
use App\Jobs\GenerateAiReply;
use App\Models\AiConversation;
use App\Services\Ai\AiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

        // Paywall (#32): after the free monthly quota, an active subscription is
        // required. 402 tells the client to show the subscribe screen.
        $user = $request->user();
        if (! $user->hasActiveAiSubscription()
            && $user->aiMessagesThisMonth() >= (int) config('marketplace.ai_free_monthly', 10)) {
            abort(402, 'Free FermachiAI limit reached for this month.');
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

    protected function authorizeOwner(Request $request, AiConversation $conversation): void
    {
        abort_unless($conversation->user_id === $request->user()->id, 403);
    }
}
