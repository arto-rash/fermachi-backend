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

        // "Bitki mühafizəsi" is a new root: pesticides were previously homeless.
        if (! DB::table('categories')->where('slug', 'plant-protection')->exists()) {
            DB::table('categories')->insert([
                'slug' => 'plant-protection',
                'type' => 'goods',
                'name' => 'Bitki mühafizəsi',
                'default_price_unit' => 'per_item',
                'description' => 'Herbisid, insektisid və fungisidlər.',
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
