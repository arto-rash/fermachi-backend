<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Most payments belong to a booking (escrow). Platform fees that aren't tied
     * to any booking (e.g. a "premium listing" charge) need a null booking_id.
     * The foreign key + cascade-on-delete are unaffected.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE payments ALTER COLUMN booking_id DROP NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE payments ALTER COLUMN booking_id SET NOT NULL');
    }
};
