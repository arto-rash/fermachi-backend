<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sub- and sub-sub-categories under the goods roots, so a product reads as
 * "Gübrə › Kaliumlu gübrələr › Kalium sulfat". Idempotent (keyed on slug).
 *
 * Invoked from TWO places on purpose:
 * - the 2026_07_17 migration, which is how production gets it (deploys run
 *   `migrate`, never `db:seed`);
 * - CatalogSeeder, because on a fresh dev database the migration runs before
 *   the roots exist and skips - the seeder pass then fills the tree in.
 *
 * Shape decisions (agronomist's examples in hand): fertilizers split by
 * NUTRIENT, not application method - the agronomist's three example paths all
 * reach "kalium sulfat" through different methods, and a tree keyed on method
 * would duplicate every product under every method. Method varies per use; it
 * belongs in descriptions and FermachiAI's advice. Three levels max, and only
 * where the third genuinely helps.
 */
class TaxonomySeeder extends Seeder
{
    /**
     * Roots that didn't exist in CatalogSeeder's original 20 and are created
     * here if missing. Keyed by slug so re-running is a no-op.
     *
     * @var array<string, array{type: string, name: string, default_price_unit: string, description: string}>
     */
    public const ROOTS = [
        'plant-protection' => [
            'type' => 'goods',
            'name' => 'Bitki mühafizəsi',
            'default_price_unit' => 'per_item',
            'description' => 'Herbisid, insektisid və fungisidlər.',
        ],
        // Machinery sold outright, as opposed to the rental roots (traktor,
        // biçərdöyən…). Filing a for-sale tractor under the rental tree would
        // make "rent a tractor" return machines nobody can rent.
        'machinery-sale' => [
            'type' => 'goods',
            'name' => 'Texnika və avadanlıq satışı',
            'default_price_unit' => 'per_item',
            'description' => 'Satılan texnika, avadanlıq və ehtiyat hissələri.',
        ],
        // Lab and remote-sensing services that don't fit the field-work roots
        // (şumlama, çiləmə…). Torpaq analizi keeps its own root.
        'agro-services' => [
            'type' => 'service',
            'name' => 'Aqro xidmətlər',
            'default_price_unit' => 'per_item',
            'description' => 'Laboratoriya analizləri və sahə müşahidəsi.',
        ],
    ];

    /** @var array<string, array<int, array{slug: string, name: string, children?: array<int, array{slug: string, name: string}>}>> */
    public const TREE = [
        'fertilizer' => [
            ['slug' => 'fertilizer-nitrogen', 'name' => 'Azotlu gübrələr', 'children' => [
                ['slug' => 'fertilizer-urea', 'name' => 'Karbamid'],
                ['slug' => 'fertilizer-ammonium-nitrate', 'name' => 'Ammonium nitrat'],
                ['slug' => 'fertilizer-ammonium-sulfate', 'name' => 'Ammonium sulfat'],
            ]],
            ['slug' => 'fertilizer-phosphorus', 'name' => 'Fosforlu gübrələr', 'children' => [
                ['slug' => 'fertilizer-superphosphate', 'name' => 'Superfosfat'],
                ['slug' => 'fertilizer-ammophos', 'name' => 'Ammofos'],
            ]],
            ['slug' => 'fertilizer-potassium', 'name' => 'Kaliumlu gübrələr', 'children' => [
                ['slug' => 'fertilizer-potassium-sulfate', 'name' => 'Kalium sulfat'],
                ['slug' => 'fertilizer-potassium-chloride', 'name' => 'Kalium xlorid'],
                ['slug' => 'fertilizer-potassium-nitrate', 'name' => 'Kalium nitrat'],
            ]],
            ['slug' => 'fertilizer-complex', 'name' => 'Kompleks (NPK)', 'children' => [
                ['slug' => 'fertilizer-npk', 'name' => 'NPK gübrəsi'],
                ['slug' => 'fertilizer-nitroammophoska', 'name' => 'Nitroammofoska'],
            ]],
            ['slug' => 'fertilizer-organic', 'name' => 'Üzvi gübrələr', 'children' => [
                ['slug' => 'fertilizer-manure', 'name' => 'Peyin'],
                ['slug' => 'fertilizer-compost', 'name' => 'Kompost'],
                ['slug' => 'fertilizer-biohumus', 'name' => 'Biohumus'],
            ]],
            ['slug' => 'fertilizer-micro', 'name' => 'Mikroelementli gübrələr'],
        ],
        'seed' => [
            ['slug' => 'seed-grain', 'name' => 'Dənli bitkilər', 'children' => [
                ['slug' => 'seed-wheat', 'name' => 'Buğda toxumu'],
                ['slug' => 'seed-barley', 'name' => 'Arpa toxumu'],
                ['slug' => 'seed-corn', 'name' => 'Qarğıdalı toxumu'],
            ]],
            ['slug' => 'seed-vegetable', 'name' => 'Tərəvəz toxumları', 'children' => [
                ['slug' => 'seed-tomato', 'name' => 'Pomidor toxumu'],
                ['slug' => 'seed-cucumber', 'name' => 'Xiyar toxumu'],
                ['slug' => 'seed-potato', 'name' => 'Toxumluq kartof'],
            ]],
            ['slug' => 'seed-forage', 'name' => 'Yem bitkiləri', 'children' => [
                ['slug' => 'seed-alfalfa', 'name' => 'Yonca toxumu'],
            ]],
            ['slug' => 'seedlings', 'name' => 'Tinglər'],
        ],
        'machinery-sale' => [
            ['slug' => 'machinery-for-sale', 'name' => 'Texnika'],
            ['slug' => 'equipment-for-sale', 'name' => 'Avadanlıqlar'],
            ['slug' => 'irrigation-systems', 'name' => 'Suvarma sistemləri'],
            ['slug' => 'spare-parts', 'name' => 'Ehtiyat hissələri'],
            ['slug' => 'trailers', 'name' => 'Qoşqular'],
            ['slug' => 'smart-farming', 'name' => 'Ağıllı həllər'],
        ],
        'agro-services' => [
            ['slug' => 'agrotech-services', 'name' => 'Aqrotexniki xidmətlər'],
            ['slug' => 'water-analysis', 'name' => 'Suvarma suyunun analizi'],
            ['slug' => 'plant-analysis', 'name' => 'Bitki analizi'],
            ['slug' => 'seed-analysis', 'name' => 'Toxum analizi'],
            ['slug' => 'drone-survey', 'name' => 'Dron müşahidəsi'],
            ['slug' => 'satellite-monitoring', 'name' => 'Peyk müşahidəsi'],
            ['slug' => 'geodesy', 'name' => 'Geodeziya xidmətləri'],
            ['slug' => 'proximal-sensing', 'name' => 'Proksimal sensor xidmətləri'],
            ['slug' => 'climate-data', 'name' => 'Uzunmüddətli iqlim məlumatları'],
            ['slug' => 'gps-services', 'name' => 'GPS xidmətləri'],
            ['slug' => 'other-services', 'name' => 'Digər xidmətlər'],
        ],
        'plant-protection' => [
            ['slug' => 'herbicides', 'name' => 'Herbisidlər'],
            ['slug' => 'insecticides', 'name' => 'İnsektisidlər'],
            ['slug' => 'fungicides', 'name' => 'Fungisidlər'],
        ],
        'feed' => [
            ['slug' => 'feed-roughage', 'name' => 'Qaba yem (ot, saman)'],
            ['slug' => 'feed-compound', 'name' => 'Qarışıq yem (kombikorm)'],
            ['slug' => 'feed-grain', 'name' => 'Dən yemi'],
        ],
        'produce' => [
            ['slug' => 'produce-grain', 'name' => 'Taxıl'],
            ['slug' => 'produce-fruit', 'name' => 'Meyvə'],
            ['slug' => 'produce-vegetable', 'name' => 'Tərəvəz'],
        ],
        'livestock' => [
            ['slug' => 'livestock-cattle', 'name' => 'İribuynuzlu mal-qara'],
            ['slug' => 'livestock-sheep', 'name' => 'Qoyun və keçi'],
            ['slug' => 'livestock-poultry', 'name' => 'Quşçuluq'],
        ],
    ];

    public function run(): void
    {
        $now = now();

        // Roots that CatalogSeeder's original 20 didn't cover.
        foreach (self::ROOTS as $slug => $root) {
            if (DB::table('categories')->where('slug', $slug)->exists()) {
                continue;
            }
            DB::table('categories')->insert($root + [
                'slug' => $slug,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        foreach (self::TREE as $rootSlug => $children) {
            $root = DB::table('categories')->where('slug', $rootSlug)->first();
            if (! $root) {
                continue; // Root not present in this environment: skip, don't fail.
            }
            $this->insertChildren((array) $root, $children);
        }
    }

    /**
     * @param  array<string, mixed>  $parent
     * @param  array<int, array{slug: string, name: string, children?: array<int, array{slug: string, name: string}>}>  $nodes
     */
    private function insertChildren(array $parent, array $nodes): void
    {
        $now = now();
        foreach ($nodes as $i => $node) {
            $existing = DB::table('categories')->where('slug', $node['slug'])->first();
            if (! $existing) {
                $id = DB::table('categories')->insertGetId([
                    'parent_id' => $parent['id'],
                    // Type and pricing default inherit down the branch, so a
                    // "Kalium sulfat" listing behaves exactly like a "Gübrə" one.
                    'type' => $parent['type'],
                    'name' => $node['name'],
                    'slug' => $node['slug'],
                    'default_price_unit' => $parent['default_price_unit'],
                    'icon' => $parent['icon'] ?? null,
                    'is_active' => true,
                    'sort_order' => $i,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $existing = (object) ['id' => $id, 'type' => $parent['type'],
                    'default_price_unit' => $parent['default_price_unit'], 'icon' => $parent['icon'] ?? null];
            }
            if (! empty($node['children'])) {
                $this->insertChildren((array) $existing, $node['children']);
            }
        }
    }
}
