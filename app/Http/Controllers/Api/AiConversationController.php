<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AiConversationResource;
use App\Http\Resources\AiMessageResource;
use App\Models\AiConversation;
use App\Services\Ai\AiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @group FermachiAI
 *
 * The in-app AI assistant. Each user can keep several saved chats; the assistant
 * is given a brief summary of the user's farms as context.
 */
class AiConversationController extends Controller
{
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
            ->paginate(50);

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
     * Send a user message and get the assistant reply. Streams SSE when the
     * client requests it (?stream=1 or Accept: text/event-stream); otherwise
     * returns the saved assistant message as JSON.
     */
    public function messages(Request $request, AiConversation $conversation): JsonResponse|StreamedResponse
    {
        $this->authorizeOwner($request, $conversation);

        $data = $request->validate([
            'content' => ['required', 'string', 'max:4000'],
            'stream' => ['nullable', 'boolean'],
        ]);

        // Is this the first message? If so, we'll auto-title the chat after the reply.
        $isFirst = $conversation->messages()->count() === 0;

        $conversation->messages()->create(['role' => 'user', 'content' => $data['content']]);
        $conversation->forceFill([
            // Temporary fallback title; replaced by a short AI-generated one below.
            'title' => $conversation->title ?: Str::limit(trim($data['content']), 60, '…'),
            'last_message_at' => now(),
        ])->save();

        $wantsStream = $request->boolean('stream')
            || str_contains((string) $request->header('Accept'), 'text/event-stream');

        if (! $wantsStream) {
            $text = $this->ai->complete($conversation);
            $assistant = $conversation->messages()->create(['role' => 'assistant', 'content' => $text]);
            $this->maybeAutoTitle($conversation, $isFirst, $data['content']);
            $conversation->update(['last_message_at' => now()]);

            return response()->json([
                'message' => AiMessageResource::make($assistant),
                'conversation' => AiConversationResource::make($conversation->fresh()->loadCount('messages')),
            ]);
        }

        return response()->stream(function () use ($conversation, $isFirst, $data) {
            $full = '';
            try {
                $full = $this->ai->stream($conversation, function (string $delta) {
                    echo 'data: '.json_encode(['type' => 'delta', 'content' => $delta])."\n\n";
                    $this->flushOutput();
                });
            } catch (\Throwable $e) {
                report($e);
                echo 'data: '.json_encode(['type' => 'error', 'error' => 'The assistant is unavailable right now.'])."\n\n";
                $this->flushOutput();
            }

            $assistant = $conversation->messages()->create(['role' => 'assistant', 'content' => $full]);
            $this->maybeAutoTitle($conversation, $isFirst, $data['content']);
            $conversation->update(['last_message_at' => now()]);

            echo 'data: '.json_encode(['type' => 'done', 'message_id' => $assistant->id, 'title' => $conversation->title])."\n\n";
            $this->flushOutput();
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no', // disable nginx buffering so chunks arrive live
        ]);
    }

    /**
     * On the first exchange, replace the fallback title with a short, generalized
     * AI-generated one (best-effort).
     */
    protected function maybeAutoTitle(AiConversation $conversation, bool $isFirst, string $firstMessage): void
    {
        if (! $isFirst) {
            return;
        }
        $title = $this->ai->generateTitle($firstMessage);
        if ($title) {
            $conversation->title = $title;
        }
    }

    protected function authorizeOwner(Request $request, AiConversation $conversation): void
    {
        abort_unless($conversation->user_id === $request->user()->id, 403);
    }

    protected function flushOutput(): void
    {
        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
}
