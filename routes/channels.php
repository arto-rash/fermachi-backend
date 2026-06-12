<?php

use App\Models\Conversation;
use Illuminate\Support\Facades\Broadcast;

// Per-user channel for notifications + cross-screen message badges.
// (Laravel's notification broadcast channel is `App.Models.User.{id}`.)
Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

// A conversation's live message stream — only its participants may listen.
Broadcast::channel('conversation.{conversation}', function ($user, Conversation $conversation) {
    return $conversation->participants()->whereKey($user->id)->exists();
});
