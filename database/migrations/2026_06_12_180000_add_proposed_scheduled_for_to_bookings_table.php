<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            // A schedule change is a PROPOSAL, not a unilateral edit: it lands
            // here and only moves into `scheduled_for` when the other side
            // agrees (same consent flow as price).
            $table->timestamp('proposed_scheduled_for')->nullable()->after('scheduled_for');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('proposed_scheduled_for');
        });
    }
};
