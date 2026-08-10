<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lets the `listings` table carry imported partner catalogues (tapagro.az)
     * alongside our members' own listings, so discovery stays one query and one
     * paginator. Imported rows are referral-only; the transactable paths are
     * blocked in policy/validation, not by living somewhere else.
     */
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            // Default 'fermachi' grandfathers every existing row in as our own.
            $table->string('source')->default('fermachi')->index();
            // The partner's own product id, and the page we send members to.
            $table->string('external_id')->nullable();
            $table->string('external_url')->nullable();
            // Partner rows have no Fermachi user, so the card falls back to
            // the partner's shop name where a provider name would normally go.
            $table->string('external_store_name')->nullable();
            $table->timestamp('synced_at')->nullable();

            // One row per partner product; the importer upserts on this.
            $table->unique(['source', 'external_id']);
        });

        // Imported rows have no Fermachi seller behind them. A synthetic user
        // would leak into admin lists, chat and notifications, so the column
        // goes nullable instead.
        DB::statement('ALTER TABLE listings ALTER COLUMN provider_id DROP NOT NULL');

        // Discovery searches with `title ilike '%term%'`, which cannot use a
        // btree index and starts seq-scanning once the partner catalogue lands.
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement('CREATE INDEX listings_title_trgm_idx ON listings USING gin (title gin_trgm_ops)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS listings_title_trgm_idx');

        // Partner rows cannot satisfy a NOT NULL provider, so drop them before
        // restoring the constraint.
        DB::table('listings')->where('source', '!=', 'fermachi')->delete();
        DB::statement('ALTER TABLE listings ALTER COLUMN provider_id SET NOT NULL');

        Schema::table('listings', function (Blueprint $table) {
            $table->dropUnique(['source', 'external_id']);
            $table->dropColumn(['source', 'external_id', 'external_url', 'external_store_name', 'synced_at']);
        });
    }
};
