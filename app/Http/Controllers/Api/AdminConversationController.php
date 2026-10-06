<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Events\MessageSent;
use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreMessageRequest;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use App\Support\AdminAudit;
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
        $query = Conversation::with('participants.roles')
            ->has('messages')
            ->orderByDesc('last_message_at');

        // A participant's name or phone, or the booking reference it belongs to.
        if ($request->filled('q')) {
            $q = '%'.$request->string('q').'%';
            $query->where(fn ($w) => $w
                ->whereHas('participants', fn ($u) => $u->where(fn ($p) => $p->where('name', 'ilike', $q)->orWhere('phone', 'ilike', $q)))
                ->orWhereHas('booking', fn ($b) => $b->where('reference', 'ilike', $q)));
        }

        $conversations = $query->paginate($this->perPage($request));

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

        AdminAudit::record($request->user(), AdminAction::ConversationReplied, AdminAudit::CONVERSATION, $conversation->id);

        // Realtime is a nicety; the thread polls. Never fail a send on it.
        try {
            broadcast(new MessageSent($message->load('sender', 'conversation.participants')));
        } catch (\Throwable $e) {
            report($e);
        }

        return MessageResource::make($message->load('sender'));
    }
}
