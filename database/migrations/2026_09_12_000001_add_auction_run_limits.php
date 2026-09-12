<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A product may go to auction a limited number of times (three by default).
 *
 * The count lives on the listing rather than being derived from `auctions`,
 * because a still-draft run is hard-deleted when a seller flips `sale_mode`
 * back to `fixed` - a row count would silently forgive an attempt. The counter
 * is claimed in AuctionEngine::start(), the one place a run actually begins,
 * so an abandoned draft costs nothing and a started run always costs one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            // Runs that have actually started. Only ever goes up.
            $table->unsignedSmallInteger('auction_runs_used')->default(0)->after('lot_grade');
            // An admin's grant. Null means the config default applies.
            $table->unsignedSmallInteger('auction_runs_allowed')->nullable()->after('auction_runs_used');
            // Who gave the extra attempts, and when. There is no audit log in
            // this app, so an ungranted question three months later is lost.
            $table->foreignId('auction_runs_granted_by')->nullable()->after('auction_runs_allowed')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('auction_runs_granted_at')->nullable()->after('auction_runs_granted_by');
        });

        Schema::table('auctions', function (Blueprint $table) {
            // Which attempt this run is: 1, 2, 3. Null until it starts, which
            // lines up exactly with `starts_at`.
            $table->unsignedSmallInteger('run_no')->nullable()->after('lot_number');
        });

        // Backfill. `starts_at` is written only by AuctionEngine::start(), so
        // "has started" is exact and the ordinals cannot drift.
        DB::statement(<<<'SQL'
            WITH ranked AS (
                SELECT id, row_number() OVER (PARTITION BY listing_id ORDER BY id) AS rn
                FROM auctions
                WHERE starts_at IS NOT NULL
            )
            UPDATE auctions a SET run_no = r.rn FROM ranked r WHERE a.id = r.id
        SQL);

        DB::statement(<<<'SQL'
            UPDATE listings l SET auction_runs_used = COALESCE((
                SELECT count(*) FROM auctions a
                WHERE a.listing_id = l.id AND a.starts_at IS NOT NULL
            ), 0)
        SQL);
    }

    public function down(): void
    {
        Schema::table('auctions', function (Blueprint $table) {
            $table->dropColumn('run_no');
        });

        Schema::table('listings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('auction_runs_granted_by');
            $table->dropColumn(['auction_runs_used', 'auction_runs_allowed', 'auction_runs_granted_at']);
        });
    }
};
