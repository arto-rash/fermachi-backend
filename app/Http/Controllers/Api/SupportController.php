<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Resources\SupportMessageResource;
use App\Http\Resources\SupportThreadResource;
use App\Models\SupportThread;
use App\Models\User;
use App\Notifications\SupportMessageNotification;
use App\Notifications\SupportReplyNotification;
use App\Notifications\SupportResolvedNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Notification;

/**
 * @group Support
 *
 * One-on-one help chat between a member and the admin team. Each user has a
 * single ongoing thread; any admin can read and reply.
 */
class SupportController extends Controller
{
    // ----------------------------------------------------------------- Member

    public function show(Request $request): SupportThreadResource
    {
        $thread = SupportThread::firstOrCreate(['user_id' => $request->user()->id]);
        $thread->forceFill(['user_read_at' => now()])->save();

        return SupportThreadResource::make($thread->load(['messages.sender']));
    }

    public function sendMessage(Request $request): SupportMessageResource
    {
        $data = $request->validate([
            'body' => ['nullable', 'required_without:attachment_url', 'string', 'max:4000'],
            'attachment_url' => ['nullable', 'url', 'max:500'],
        ]);
        $user = $request->user();

        $thread = SupportThread::firstOrCreate(['user_id' => $user->id]);

        $message = $thread->messages()->create([
            'sender_id' => $user->id,
            'body' => $data['body'] ?? null,
            'attachment_url' => $data['attachment_url'] ?? null,
        ]);
        $thread->forceFill(['status' => 'open', 'last_message_at' => now(), 'user_read_at' => now()])->save();

        Notification::send(
            User::role(UserRole::Admin->value)->get(),
            new SupportMessageNotification($thread, $message),
        );

        return SupportMessageResource::make($message->load('sender'));
    }

    // ------------------------------------------------------------------ Admin

    public function adminIndex(Request $request): AnonymousResourceCollection
    {
        $status = $request->filled('status') ? $request->string('status')->toString() : 'open';

        $query = SupportThread::query()
            // A thread is created when a member opens support; don't surface it to
            // admins until they've actually written something.
            ->has('messages')
            ->with(['user', 'latestMessage'])
            // Unread for the admin = messages from the member newer than admin_read_at.
            ->withCount(['messages as unread_count' => fn ($q) => $q
                ->whereColumn('support_messages.sender_id', 'support_threads.user_id')
                ->whereRaw('support_messages.created_at > COALESCE(support_threads.admin_read_at, to_timestamp(0))')])
            ->orderByDesc('last_message_at');

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        return SupportThreadResource::collection($query->paginate(25));
    }

    public function adminShow(Request $request, SupportThread $thread): SupportThreadResource
    {
        $thread->forceFill(['admin_read_at' => now()])->save();

        return SupportThreadResource::make($thread->load(['user', 'messages.sender']));
    }

    public function adminReply(Request $request, SupportThread $thread): SupportMessageResource
    {
        $data = $request->validate([
            'body' => ['nullable', 'required_without:attachment_url', 'string', 'max:4000'],
            'attachment_url' => ['nullable', 'url', 'max:500'],
        ]);

        $message = $thread->messages()->create([
            'sender_id' => $request->user()->id,
            'body' => $data['body'] ?? null,
            'attachment_url' => $data['attachment_url'] ?? null,
        ]);
        $thread->forceFill(['status' => 'open', 'last_message_at' => now(), 'admin_read_at' => now()])->save();

        $thread->user?->notify(new SupportReplyNotification($thread, $message));

        return SupportMessageResource::make($message->load('sender'));
    }

    public function adminResolve(Request $request, SupportThread $thread): SupportThreadResource
    {
        $thread->forceFill(['status' => 'resolved', 'resolved_at' => now()])->save();

        $thread->user?->notify(new SupportResolvedNotification($thread));

        return SupportThreadResource::make($thread->load(['user', 'latestMessage']));
    }

    /**
     * The member rates their resolved support session (1–5) with optional
     * feedback. Only the thread owner can rate, and only once it's resolved.
     */
    public function rate(Request $request): SupportThreadResource
    {
        $data = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'feedback' => ['nullable', 'string', 'max:2000'],
        ]);

        $thread = SupportThread::where('user_id', $request->user()->id)->firstOrFail();
        abort_unless($thread->status === 'resolved', 422, 'Support session is not resolved.');

        $thread->forceFill([
            'rating' => $data['rating'],
            'feedback' => $data['feedback'] ?? null,
        ])->save();

        return SupportThreadResource::make($thread->fresh()->load(['user', 'latestMessage']));
    }
}
