<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A hand-picked front row for the marketplace.
 *
 * The imported catalogue is 19,000 rows deep and its photos range from studio
 * product shots to a phone picture of a yard. Whichever happens to sort first
 * is what a new visitor judges the whole marketplace by, so a small set is
 * chosen on how the listing actually looks and pinned above the rest.
 *
 * Distinct from `premium_until`, which is a paid promotion our own members buy.
 * This is editorial and applies only to imported rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            // Lower sorts first. Null means not featured, which is almost every row.
            $table->unsignedSmallInteger('featured_rank')->nullable()->after('premium_until');
            $table->index('featured_rank');
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropIndex(['featured_rank']);
            $table->dropColumn('featured_rank');
        });
    }
};
