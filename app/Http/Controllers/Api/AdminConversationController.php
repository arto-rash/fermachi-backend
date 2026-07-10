<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Admin
 *
 * Read-only oversight of user-to-user conversations for safety/moderation.
 * Admin only (routes sit behind the admin middleware); admins never post here.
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
}
