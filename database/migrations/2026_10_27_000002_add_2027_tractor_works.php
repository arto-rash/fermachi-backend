<?php

use App\Models\Category;
use Database\Seeders\TractorServiceSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The works the 2026–2027 tariff sheet adds (Joker, Tiger, Qaysaq mala, the
 * fertiliser combos, Su nasosu, cotton picking). The seeder only creates what
 * is missing, so admin edits to the existing works stay; then every work's
 * order follows the seeder's (it isn't admin-editable). Deploys never seed.
 */
return new class extends Migration
{
    private const NEW = [
        'disc-ripper', 'heavy-disc-harrow', 'crust-harrow', 'fertilizer-sowing',
        'fertilizer-cultivation', 'water-pump', 'cotton-picking', 'cotton-repicking',
    ];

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
        $ids = Category::whereIn('slug', self::NEW)->pluck('id');
        DB::table('tractor_services')->whereIn('category_id', $ids)->delete();
        Category::whereIn('id', $ids)->delete();
    }
};
