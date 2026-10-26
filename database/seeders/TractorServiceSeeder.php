<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Setting;
use App\Models\TractorService;
use Illuminate\Database\Seeder;

/**
 * The tractor works a farmer can book (see FLOWS.md "Traktor işi"), with the
 * founder's reference economics per hectare: price (2026–2027 tariffs), fuel
 * litres, operator pay.
 * Each work is a service category under the root it belongs to, so marketplace
 * filters on the root and equipment that lists the root keep matching.
 *
 * Idempotent: run from a migration (deploys never seed) and from CatalogSeeder.
 * On a fresh database the migration runs before the roots exist and skips.
 */
class TractorServiceSeeder extends Seeder
{
    /** A root for the cultivation works, which had none. */
    public const NEW_ROOT = ['slug' => 'soil-cultivation', 'name' => 'Becərmə', 'description' => 'Torpağın becərilməsi və şırım işləri.'];

    /** root slug => [slug, Azerbaijani name, price AZN/ha, fuel l/ha, operator AZN/ha] */
    public const SERVICES = [
        'plowing' => [
            ['primary-ploughing', 'Şum', 70, 35, 8],
            ['second-ploughing', '2-ci şum', 60, 35, 8],
            ['chisel', 'Çizel', 26, 15, 4],
            ['ripper', 'Riper', 50, 45, 8],
        ],
        'harrowing' => [
            ['harrow', 'Mala', 31, 25, 6],
            ['rotary-harrow', 'Rotor mala', 40, 25, 6],
            ['tandem-disc', 'Tandem disk', 30, 15, 5],
        ],
        'planting' => [
            ['cotton-sowing', 'Pambıq səpini', 22, 12, 5],
            ['cotton-resowing', 'Təkrar pambıq səpini', 22, 12, 5],
        ],
        'spraying' => [
            ['crop-spraying', 'Dərman səpini', 18, 5, 3],
            ['fertilizer-spreading', 'Gübrə səpini', 20, 10, 3],
        ],
        'soil-cultivation' => [
            ['cultivation', 'Kultivasiya', 22, 10, 5],
            ['rotary-cultivator', 'Rotor kultivator', 50, 20, 5],
            ['ridging', 'Tirə vurma', 25, 15, null],
            ['furrowing', 'Şırım açma', 18, 10, 4],
            ['residue-mulching', 'Çöp doğrama', 25, 10, 4],
        ],
    ];

    /**
     * When each work is in season in Azerbaijan (months 1–12), for the home
     * "Mövsümün işləri" row. Admins change them under Traktor qiymətləri.
     */
    public const SEASONS = [
        'primary-ploughing' => [3, 4, 9, 10, 11],
        'second-ploughing' => [3, 4, 10, 11],
        'chisel' => [8, 9, 10],
        'ripper' => [8, 9, 10],
        'harrow' => [3, 4, 5, 9, 10],
        'rotary-harrow' => [3, 4, 5, 9, 10],
        'tandem-disc' => [3, 4, 9, 10],
        'cotton-sowing' => [4, 5],
        'cotton-resowing' => [5],
        'crop-spraying' => [4, 5, 6, 7, 8],
        'fertilizer-spreading' => [2, 3, 4, 9, 10],
        'cultivation' => [4, 5, 6, 7],
        'rotary-cultivator' => [3, 4, 9, 10],
        'ridging' => [4, 5],
        'furrowing' => [4, 5, 6],
        'residue-mulching' => [7, 8, 9, 10],
    ];

    /** Every tractor-work slug, flat. */
    public static function slugs(): array
    {
        return collect(self::SERVICES)->flatten(1)->pluck(0)->all();
    }

    public function run(): void
    {
        // The existing roots come from CatalogSeeder; nothing to hang onto yet.
        if (! Category::where('slug', 'plowing')->exists()) {
            return;
        }

        Category::updateOrCreate(
            ['slug' => self::NEW_ROOT['slug']],
            ['type' => 'service', 'name' => self::NEW_ROOT['name'], 'description' => self::NEW_ROOT['description'],
                'default_price_unit' => 'per_hectare', 'is_active' => true],
        );

        $order = 0;
        foreach (self::SERVICES as $rootSlug => $services) {
            $root = Category::where('slug', $rootSlug)->first();
            if (! $root) {
                continue;
            }
            foreach ($services as [$slug, $name, $price, $fuel, $operator]) {
                $order++;
                $category = Category::updateOrCreate(
                    ['slug' => $slug],
                    ['parent_id' => $root->id, 'type' => 'service', 'name' => $name,
                        'default_price_unit' => 'per_hectare', 'is_active' => true, 'sort_order' => $order],
                );
                // Admins edit the economics later: only create, never overwrite.
                TractorService::firstOrCreate(
                    ['category_id' => $category->id],
                    ['reference_price_per_ha' => $price, 'fuel_l_per_ha' => $fuel,
                        'operator_rate_per_ha' => $operator, 'sort_order' => $order, 'is_active' => true,
                        'season_months' => self::SEASONS[$slug] ?? null],
                );
            }
        }

        if (Setting::getValue('tractor.fuel_price_per_l') === null) {
            Setting::putValue('tractor.fuel_price_per_l', 1.0);
        }
    }
}
