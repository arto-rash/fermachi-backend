<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Timed auctions (Hərrac).
 *
 * - `auctions`: one row per run of a lot. A listing can be relisted, so it may
 *   own several rows over time but only one that is still active (partial
 *   unique index below).
 * - `auction_bidders`: each bidder's hidden ceiling (max bid) and their
 *   anonymous alias number within the auction. The proxy engine reads this.
 * - `bids`: the public, immutable history rendered as "Təklifçi 3 · 1 250 ₼".
 * - `auction_watchers`: the watchlist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auctions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('listing_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seller_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('draft');
            $table->decimal('starting_price', 12, 2);
            $table->decimal('reserve_price', 12, 2)->nullable();
            $table->decimal('current_price', 12, 2)->nullable();
            $table->unsignedInteger('bid_count')->default(0);
            $table->unsignedInteger('bidder_count')->default(0);
            $table->foreignId('leading_bidder_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('winner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('hammer_price', 12, 2)->nullable();
            $table->unsignedSmallInteger('duration_days');
            $table->timestamp('scheduled_start_at')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('original_ends_at')->nullable();
            $table->unsignedSmallInteger('extension_count')->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('reserve_decision_due_at')->nullable();
            $table->timestamp('payment_due_at')->nullable();
            $table->timestamp('ending_soon_notified_at')->nullable();
            $table->timestamp('payment_reminder_sent_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('ends_at');
            $table->index(['status', 'ends_at']);
        });

        // One active run per listing: a relist may only start once the previous
        // run is over. `sold` counts as active until the order is paid or swept
        // to `unpaid`, so a relist cannot race a live order.
        DB::statement(
            "CREATE UNIQUE INDEX auctions_one_active_per_listing ON auctions (listing_id) ".
            "WHERE status IN ('draft', 'scheduled', 'live', 'reserve_not_met', 'sold')"
        );

        Schema::create('auction_bidders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('auction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('alias_no');
            $table->decimal('max_amount', 12, 2);
            $table->timestamp('max_set_at');
            $table->timestamps();

            $table->unique(['auction_id', 'user_id']);
            $table->unique(['auction_id', 'alias_no']);
        });

        Schema::create('bids', function (Blueprint $table) {
            $table->id();
            $table->foreignId('auction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bidder_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('alias_no');
            // The price the auction stood at after this row.
            $table->decimal('amount', 12, 2);
            // The bidder's ceiling at that moment (never shown to others).
            $table->decimal('max_amount', 12, 2);
            // `bid` = an explicit placement, `auto` = the proxy answering for a leader.
            $table->string('kind', 8)->default('bid');
            $table->timestamp('created_at')->nullable();

            $table->index(['auction_id', 'id']);
            $table->index(['auction_id', 'bidder_id']);
        });

        Schema::create('auction_watchers', function (Blueprint $table) {
            $table->foreignId('auction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->primary(['auction_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auction_watchers');
        Schema::dropIfExists('bids');
        Schema::dropIfExists('auction_bidders');
        DB::statement('DROP INDEX IF EXISTS auctions_one_active_per_listing');
        Schema::dropIfExists('auctions');
    }
};
