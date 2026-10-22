<?php

namespace App\Http\Controllers\Api;

use App\Events\MessageSent;
use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMessageRequest;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Messaging
 */
class ConversationController extends Controller
{
    use Paginates;

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $conversations = Conversation::whereHas('participants', fn ($q) => $q->where('users.id', $user->id))
            ->with(['participants.roles', 'lastMessage'])
            // Unread = messages from others sent after my last_read_at (never read → all).
            ->withCount(['messages as unread_count' => fn ($q) => $q
                ->where('sender_id', '!=', $user->id)
                ->whereRaw(
                    'messages.created_at > COALESCE((SELECT cp.last_read_at FROM conversation_participants cp WHERE cp.conversation_id = conversations.id AND cp.user_id = ?), to_timestamp(0))',
                    [$user->id],
                ),
            ])
            ->orderByDesc('last_message_at')
            ->paginate($this->perPage($request));

        return ConversationResource::collection($conversations);
    }

    public function show(Request $request, Conversation $conversation): ConversationResource
    {
        $this->authorize('view', $conversation);

        $conversation->load(['participants.roles', 'messages.sender.roles']);

        return ConversationResource::make($conversation);
    }

    public function messages(Request $request, Conversation $conversation): AnonymousResourceCollection
    {
        $this->authorize('view', $conversation);

        return MessageResource::collection(
            $conversation->messages()->with('sender.roles')->latest()->paginate($this->perPage($request, 50))
        );
    }

    public function sendMessage(StoreMessageRequest $request, Conversation $conversation): MessageResource
    {
        $this->authorize('reply', $conversation);

        $message = $conversation->messages()->create([
            'sender_id' => $request->user()->id,
            'body' => $request->input('body'),
            'attachment_url' => $request->input('attachment_url'),
        ]);

        $conversation->update(['last_message_at' => now()]);
        $conversation->participants()->updateExistingPivot(
            $request->user()->id,
            ['last_read_at' => now()]
        );

        // Push it to the other participants in real time. Never let a transport
        // hiccup (e.g. Reverb down) fail the send – polling is the fallback.
        try {
            broadcast(new MessageSent($message->load('sender', 'conversation.participants')));
        } catch (\Throwable $e) {
            report($e);
        }

        return MessageResource::make($message->load('sender'));
    }

    public function markRead(Request $request, Conversation $conversation): ConversationResource
    {
        $this->authorize('view', $conversation);

        $conversation->participants()->updateExistingPivot(
            $request->user()->id,
            ['last_read_at' => now()]
        );

        return ConversationResource::make($conversation->load('participants'));
    }
}
