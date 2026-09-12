<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\Paginates;
use App\Events\MessageSent;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMessageRequest;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Support\HouseSeller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Admin
 *
 * Oversight of user-to-user conversations for safety/moderation.
 *
 * Read-only with one exception: Fermachi sells its own stock through the house
 * account, and a buyer who wins one of those lots gets an order thread with it.
 * Nobody can log in as the house account, so an admin answers on its behalf.
 * They cannot post into anyone else's thread.
 */
class AdminConversationController extends Controller
{
    use Paginates;

    public function index(Request $request): AnonymousResourceCollection
    {
        $conversations = Conversation::with('participants.roles')
            ->has('messages')
            ->orderByDesc('last_message_at')
            ->paginate($this->perPage($request));

        return ConversationResource::collection($conversations);
    }

    public function show(Request $request, Conversation $conversation): ConversationResource
    {
        $conversation->load(['participants.roles', 'messages.sender.roles']);

        return ConversationResource::make($conversation);
    }

    public function messages(Request $request, Conversation $conversation): AnonymousResourceCollection
    {
        return MessageResource::collection(
            $conversation->messages()->with('sender.roles')->latest()->paginate($this->perPage($request, 50))
        );
    }

    /**
     * Answer as the house account. Only in threads the house account is in, so
     * an admin cannot put words in a member's mouth.
     */
    public function reply(StoreMessageRequest $request, Conversation $conversation): MessageResource
    {
        $house = HouseSeller::user();
        if ($house === null || ! $conversation->participants()->whereKey($house->id)->exists()) {
            abort(403, 'This conversation is not Fermachi\'s to answer.');
        }

        $message = $conversation->messages()->create([
            'sender_id' => $house->id,
            'body' => $request->input('body'),
            'attachment_url' => $request->input('attachment_url'),
        ]);

        $conversation->update(['last_message_at' => now()]);
        $conversation->participants()->updateExistingPivot($house->id, ['last_read_at' => now()]);

        // Realtime is a nicety; the thread polls. Never fail a send on it.
        try {
            broadcast(new MessageSent($message->load('sender', 'conversation.participants')));
        } catch (\Throwable $e) {
            report($e);
        }

        return MessageResource::make($message->load('sender'));
    }
}
