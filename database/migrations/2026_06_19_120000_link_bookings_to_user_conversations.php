<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Conversations become per user-pair (persistent across bookings) instead of
     * one-per-booking. A booking now points at the shared conversation via
     * bookings.conversation_id. Existing per-booking conversations are linked
     * back to their booking, and the auto-generated "Booking <ref>" subjects are
     * cleared so threads display the other person's name.
     */
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
        });

        DB::statement(
            'UPDATE bookings SET conversation_id = '
            .'(SELECT c.id FROM conversations c WHERE c.booking_id = bookings.id ORDER BY c.id LIMIT 1)'
        );

        DB::table('conversations')->update(['subject' => null]);
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('conversation_id');
        });
    }
};
