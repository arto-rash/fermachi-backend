<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\Conversation;

/**
 * Attach a booking to the chat thread between its two principals, creating the
 * thread on first contact. One thread per user pair, reused across bookings,
 * so the whole history stays in one place and the list shows the person's
 * name rather than a reference. Shared by the booking controller and the
 * auction engine (a won lot becomes an order the same way an accepted request does).
 */
class BookingConversation
{
    public static function ensure(Booking $booking): void
    {
        // Already attached to a thread (e.g. an earlier booking between these users).
        if ($booking->conversation_id) {
            return;
        }

        $pair = array_values(array_unique(array_filter([$booking->customer_id, $booking->provider_id])));
        if (count($pair) < 2) {
            return;
        }

        $conversation = Conversation::query()
            ->whereHas('participants', fn ($q) => $q->where('user_id', $pair[0]))
            ->whereHas('participants', fn ($q) => $q->where('user_id', $pair[1]))
            ->whereDoesntHave('participants', fn ($q) => $q->whereNotIn('user_id', $pair))
            ->orderBy('id')
            ->first()
            ?? Conversation::create(['last_message_at' => now()]);

        $conversation->participants()->syncWithoutDetaching($pair);
        $booking->forceFill(['conversation_id' => $conversation->id])->save();
    }
}
