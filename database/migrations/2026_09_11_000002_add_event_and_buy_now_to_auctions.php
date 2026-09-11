<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two ways to take a lot, and the sale it belongs to.
 *
 * `buy_now_price` ends the wait: while nobody has bid, a buyer can take the
 * machine outright at the seller's price instead of sitting through the sale.
 * `event_id` files the lot into a sale, from which it inherits its close time;
 * `duration_days` therefore becomes optional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->foreignId('event_id')->nullable()->after('seller_id')
                ->constrained('auction_events')->nullOnDelete();
            // Lot number within the sale; also sets the closing order.
            $table->unsignedInteger('lot_number')->nullable()->after('event_id');
            $table->decimal('buy_now_price', 12, 2)->nullable()->after('reserve_price');
            // Set when the lot was taken outright rather than bid for.
            $table->timestamp('bought_now_at')->nullable()->after('closed_at');
            $table->unsignedSmallInteger('duration_days')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('event_id');
            $table->dropColumn(['lot_number', 'buy_now_price', 'bought_now_at']);
        });
    }
};
