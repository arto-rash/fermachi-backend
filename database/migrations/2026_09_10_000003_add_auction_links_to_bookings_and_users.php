<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A won auction settles as an ordinary goods order, so the order points back at
 * the auction it came from (commission rate, payment deadline). A winner who
 * lets that order lapse collects a strike.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('auction_id')->nullable()->after('listing_id')
                ->constrained()->nullOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('auction_strikes')->default(0)->after('rating_count');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('auction_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('auction_strikes');
        });
    }
};
