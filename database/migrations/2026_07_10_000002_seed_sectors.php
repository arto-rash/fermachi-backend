<?php

use Database\Seeders\SectorSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Populate the production sectors on deploy. The deploy pipeline runs
 * `migrate --force` but not `db:seed`, so this data migration guarantees the 13
 * sectors exist in every environment. Idempotent (SectorSeeder upserts by slug).
 */
return new class extends Migration
{
    public function up(): void
    {
        (new SectorSeeder)->run();
    }

    public function down(): void
    {
        // Leave the taxonomy in place; dropping the table (previous migration)
        // already removes these rows on a full rollback.
    }
};
