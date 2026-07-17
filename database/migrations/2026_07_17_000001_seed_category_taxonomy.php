<?php

use Database\Seeders\TaxonomySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds sort_order and plants the category taxonomy (see TaxonomySeeder for the
 * tree and the shape rationale). A migration because production deploys run
 * `migrate`, never `db:seed`. On a FRESH database this runs before the roots
 * exist and quietly does nothing - CatalogSeeder re-invokes the same seeder
 * after creating them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('categories', 'sort_order')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->unsignedSmallInteger('sort_order')->default(0)->after('is_active');
            });
        }

        (new TaxonomySeeder)->run();
    }

    public function down(): void
    {
        // Re-point listings/bookings on removed nodes at their branch root so
        // nothing goes orphaned, then drop the added nodes.
        $slugs = [];
        $walk = function (array $nodes) use (&$walk, &$slugs) {
            foreach ($nodes as $n) {
                $slugs[] = $n['slug'];
                if (! empty($n['children'])) {
                    $walk($n['children']);
                }
            }
        };
        foreach (TaxonomySeeder::TREE as $children) {
            $walk($children);
        }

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
        DB::table('categories')->where('slug', 'plant-protection')->delete();

        if (Schema::hasColumn('categories', 'sort_order')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->dropColumn('sort_order');
            });
        }
    }
};
