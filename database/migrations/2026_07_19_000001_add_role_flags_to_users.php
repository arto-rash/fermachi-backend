<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a member self-identifies at registration: a farmer (fermer), a supplier
 * (təchizatçı), or both. Both default false for new rows; the wizard sets them.
 *
 * These drive the branching signup (which later steps to show) and client hints;
 * the actual "can they sell goods" gate keys on the seller profile's VÖEN, not on
 * `is_seller` alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_farmer')->default(false)->after('is_active');
            $table->boolean('is_seller')->default(false)->after('is_farmer');
        });

        // Backfill so nothing existing breaks: every current member keeps their
        // farmer capability, and anyone who already published a listing is a
        // seller. Deploy runs `migrate` (not `db:seed`), so the backfill lives
        // here rather than in a seeder.
        DB::table('users')->update(['is_farmer' => true]);
        DB::statement(<<<'SQL'
            UPDATE users SET is_seller = true
            WHERE EXISTS (SELECT 1 FROM listings WHERE listings.provider_id = users.id)
        SQL);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['is_farmer', 'is_seller']);
        });
    }
};
