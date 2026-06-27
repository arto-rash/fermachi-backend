<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Escrow: the job is only finished (and the held payout released) once BOTH
 * sides confirm it's done. Track each side's confirmation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->timestamp('provider_done_at')->nullable()->after('completed_at');
            $table->timestamp('customer_done_at')->nullable()->after('provider_done_at');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['provider_done_at', 'customer_done_at']);
        });
    }
};
