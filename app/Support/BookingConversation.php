<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\Conversation;

/**
 * The chat thread behind a booking.
 *
 * Ordinary bookings attach to the thread between their two principals,
 * creating it on first contact: one thread per user pair, reused across
 * bookings, so the whole history stays in one place and the list shows the
 * person's name rather than a reference. Shared by the booking controller and
 * the auction engine (a won lot becomes an order the same way an accepted
 * request does).
 *
 * Tractor jobs get a thread of their own (conversations.booking_id) holding
 * the farmer, the owner and the operator while each is on the job: people
 * join and leave as the job changes hands, and nobody sees an earlier private
 * chat (FLOWS.md "Traktor işi" → Chat).
 */
class BookingConversation
{
    public static function ensure(Booking $booking): void
    {
        if ($booking->isTractorJob()) {
            self::syncParticipants($booking);

            return;
        }

        // Already attached to a thread (e.g. an earlier booking between these users).
        if ($booking->conversation_id) {
            return;
        }

        $pair = array_values(array_unique(array_filter([$booking->customer_id, $booking->provider_id])));
        if (count($pair) < 2) {
            return;
        }

        $conversation = Conversation::query()
            ->whereNull('booking_id')
            ->whereHas('participants', fn ($q) => $q->where('user_id', $pair[0]))
            ->whereHas('participants', fn ($q) => $q->where('user_id', $pair[1]))
            ->whereDoesntHave('participants', fn ($q) => $q->whereNotIn('user_id', $pair))
            ->orderBy('id')
            ->first()
            ?? Conversation::create(['last_message_at' => now()]);

        $conversation->participants()->syncWithoutDetaching($pair);
        $booking->forceFill(['conversation_id' => $conversation->id])->save();
    }

    /**
     * Keep a tractor job's thread in step with who is on the job: the farmer,
     * the owner once an offer is accepted, and the operator once assigned.
     * Someone who leaves (an owner backing out, an operator stepping off)
     * loses the thread. A job accepted before job threads existed moves to
     * its own thread here; the old pair thread stays with the farmer and owner.
     */
    public static function syncParticipants(Booking $job): void
    {
        $people = array_values(array_unique(array_filter([$job->customer_id, $job->provider_id, $job->operator_id])));
        $current = $job->conversation_id ? Conversation::find($job->conversation_id) : null;

        if ($current && $current->booking_id !== $job->id) {
            $current = null;
        }
        if (! $current) {
            if (count($people) < 2) {
                return;
            }
            $current = Conversation::firstOrCreate(['booking_id' => $job->id], ['subject' => $job->reference, 'last_message_at' => now()]);
            $job->forceFill(['conversation_id' => $current->id])->save();
        }

        $members = $current->participants()->pluck('users.id')->all();
        $leaving = array_diff($members, $people);
        if ($leaving !== []) {
            $current->participants()->detach($leaving);
        }
        $current->participants()->syncWithoutDetaching($people);
    }
}
