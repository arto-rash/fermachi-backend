<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tractor jobs are first come, first served (21 Oct 2026): the farmer orders at
 * the work's typical price, shown on the send button, and whoever takes the job
 * works for it. The price is kept on the job so it can't drift after ordering.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('offered_price_per_ha', 10, 2)->nullable()->after('price_max_per_ha');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('offered_price_per_ha');
        });
    }
};
