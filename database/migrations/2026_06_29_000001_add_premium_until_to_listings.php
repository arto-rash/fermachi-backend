<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A listing owner can pay a flat monthly fee to make a listing "premium",
     * which floats it to the top of discovery until `premium_until` passes.
     * Null = never premium / lapsed.
     */
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->timestamp('premium_until')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropColumn('premium_until');
        });
    }
};
