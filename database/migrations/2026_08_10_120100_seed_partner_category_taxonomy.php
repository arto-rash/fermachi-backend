<?php

use Database\Seeders\TaxonomySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Re-runs TaxonomySeeder so the nodes the partner catalogue needs land in
 * production: the `machinery-sale` and `agro-services` roots with their
 * children, plus `seedlings` under `seed`. A migration because deploys run
 * `migrate`, never `db:seed`; the seeder is idempotent so this is safe to
 * re-apply, and on a fresh database CatalogSeeder invokes it again anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new TaxonomySeeder)->run();
    }

    public function down(): void
    {
        // Only the nodes this migration introduced; the 2026_07_17 migration
        // owns the rest of the tree and reverses its own.
        $slugs = ['seedlings'];
        foreach (['machinery-sale', 'agro-services'] as $root) {
            foreach (TaxonomySeeder::TREE[$root] as $node) {
                $slugs[] = $node['slug'];
            }
        }

        // Re-point anything filed under a removed node at its branch root so
        // no listing or booking is orphaned by the rollback.
        foreach ($slugs as $slug) {
            $cat = DB::table('categories')->where('slug', $slug)->first();
            if (! $cat || $cat->parent_id === null) {
                continue;
            }
            $rootId = $cat->parent_id;
            while (true) {
                $up = DB::table('categories')->where('id', $rootId)->first();
                if (! $up || $up->parent_id === null) {
                    break;
                }
                $rootId = $up->parent_id;
            }
            DB::table('listings')->where('category_id', $cat->id)->update(['category_id' => $rootId]);
            DB::table('bookings')->where('category_id', $cat->id)->update(['category_id' => $rootId]);
        }

        DB::table('categories')->whereIn('slug', $slugs)->whereNotNull('parent_id')->delete();
        DB::table('categories')->whereIn('slug', ['machinery-sale', 'agro-services'])->delete();
    }
};
