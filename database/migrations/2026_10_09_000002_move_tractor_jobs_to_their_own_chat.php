<?php

use App\Models\Booking;
use App\Support\BookingConversation;
use Illuminate\Database\Migrations\Migration;

/**
 * Tractor jobs now chat in a thread of their own (farmer, owner, operator).
 * Jobs accepted before that still point at the farmer↔owner pair thread,
 * which their operator can't open: move each onto its own thread. The pair
 * thread and its messages stay with the farmer and the owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Booking::query()
            ->where('kind', 'tractor_job')
            ->whereNotNull('conversation_id')
            ->whereNotIn('conversation_id', fn ($q) => $q->select('id')->from('conversations')->whereColumn('conversations.booking_id', 'bookings.id'))
            ->each(fn (Booking $job) => BookingConversation::syncParticipants($job));
    }

    public function down(): void
    {
        // Nothing to undo: the old pair threads were never changed.
    }
};
