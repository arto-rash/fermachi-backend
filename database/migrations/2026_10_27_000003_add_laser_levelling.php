<?php

use App\Models\Category;
use Database\Seeders\TractorServiceSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lazer mala: the tariff is "4 AZN per litre"; at about 60 l/ha that's
 * 240 ₼/ha, inside the 200–300 the market charges. Same steps as
 * 2026_10_27_000002: create what's missing, then follow the seeder's order.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new TractorServiceSeeder)->run();

        $ids = Category::whereIn('slug', TractorServiceSeeder::slugs())->pluck('id', 'slug');
        foreach (TractorServiceSeeder::slugs() as $i => $slug) {
            if (isset($ids[$slug])) {
                DB::table('tractor_services')->where('category_id', $ids[$slug])->update(['sort_order' => $i + 1]);
            }
        }
    }

    public function down(): void
    {
        $id = Category::where('slug', 'laser-levelling')->value('id');
        DB::table('tractor_services')->where('category_id', $id)->delete();
        Category::whereKey($id)->delete();
    }
};
