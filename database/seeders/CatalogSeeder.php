<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

class CatalogSeeder extends Seeder
{
    public function run(): void
    {
        // Display names are Azerbaijani; slugs stay English so they remain stable API keys.
        // type drives the listing flow: rental + service = scheduled bookings, goods = orders.
        $categories = [
            // Equipment & machinery for hire.
            ['slug' => 'tractor',     'type' => 'rental', 'name' => 'Traktor',            'default_price_unit' => 'per_hour',    'description' => 'Sürücü ilə və ya sürücüsüz traktor icarəsi.'],
            ['slug' => 'harvester',   'type' => 'rental', 'name' => 'Biçərdöyən',         'default_price_unit' => 'per_hour',    'description' => 'Məhsul yığımı üçün biçərdöyən.'],
            ['slug' => 'drone',       'type' => 'rental', 'name' => 'Aqro-dron',          'default_price_unit' => 'per_hectare', 'description' => 'Çiləmə və monitorinq üçün dron.'],
            ['slug' => 'sprayer-rig', 'type' => 'rental', 'name' => 'Çiləyici qurğu',     'default_price_unit' => 'per_hectare', 'description' => 'Geniş zolaqlı çiləyici qurğu.'],
            ['slug' => 'irrigation',  'type' => 'rental', 'name' => 'Suvarma avadanlığı', 'default_price_unit' => 'per_day',     'description' => 'Suvarma sistemləri və nasoslar.'],

            // Services & labor.
            ['slug' => 'plowing',      'type' => 'service', 'name' => 'Şumlama',           'default_price_unit' => 'per_hectare', 'description' => 'Torpağın əsas şumlanması.'],
            ['slug' => 'harrowing',    'type' => 'service', 'name' => 'Malalama',          'default_price_unit' => 'per_hectare', 'description' => 'Şumdan sonra torpağın hamarlanması.'],
            ['slug' => 'planting',     'type' => 'service', 'name' => 'Səpin',             'default_price_unit' => 'per_hectare', 'description' => 'Toxum səpini və əkin.'],
            ['slug' => 'spraying',     'type' => 'service', 'name' => 'Çiləmə',            'default_price_unit' => 'per_hectare', 'description' => 'Gübrə və ya pestisidlərlə çiləmə.'],
            ['slug' => 'harvesting',   'type' => 'service', 'name' => 'Məhsul yığımı',     'default_price_unit' => 'per_hour',    'description' => 'Biçərdöyənlə məhsul yığımı.'],
            ['slug' => 'baling',       'type' => 'service', 'name' => 'Tayqayırma',        'default_price_unit' => 'per_hour',    'description' => 'Ot və saman tayalarının hazırlanması.'],
            ['slug' => 'transport',    'type' => 'service', 'name' => 'Daşınma',           'default_price_unit' => 'per_trip',    'description' => 'Məhsulun nəql edilməsi.'],
            ['slug' => 'agronomy',     'type' => 'service', 'name' => 'Aqronom məsləhəti', 'default_price_unit' => 'per_hour',    'description' => 'Aqronom tərəfindən sahə məsləhəti.'],
            ['slug' => 'veterinary',   'type' => 'service', 'name' => 'Baytar xidməti',    'default_price_unit' => 'per_trip',    'description' => 'Heyvandarlıq üçün baytar xidməti.'],
            ['slug' => 'soil-testing', 'type' => 'service', 'name' => 'Torpaq analizi',    'default_price_unit' => 'per_hectare', 'description' => 'Torpağın laboratoriya analizi.'],
            ['slug' => 'labor-crew',   'type' => 'service', 'name' => 'İşçi briqadası',    'default_price_unit' => 'per_hour',    'description' => 'Əl əməyi üçün işçi briqadası.'],

            // Goods, inputs & produce sold by quantity.
            ['slug' => 'seed',       'type' => 'goods', 'name' => 'Toxum',           'default_price_unit' => 'per_kg',   'description' => 'Dənli və tərəvəz toxumları.'],
            ['slug' => 'fertilizer', 'type' => 'goods', 'name' => 'Gübrə',           'default_price_unit' => 'per_kg',   'description' => 'Üzvi və mineral gübrələr.'],
            ['slug' => 'feed',       'type' => 'goods', 'name' => 'Heyvan yemi',     'default_price_unit' => 'per_kg',   'description' => 'Mal-qara və quş yemi.'],
            ['slug' => 'produce',    'type' => 'goods', 'name' => 'Taxıl və məhsul',  'default_price_unit' => 'per_kg',   'description' => 'Yığılmış məhsulun satışı.'],
            ['slug' => 'livestock',  'type' => 'goods', 'name' => 'Mal-qara',        'default_price_unit' => 'per_item', 'description' => 'Heyvan satışı.'],
        ];

        foreach ($categories as $cat) {
            Category::updateOrCreate(
                ['slug' => $cat['slug']],
                $cat + ['is_active' => true],
            );
        }

        // Sub/sub-sub categories. On a fresh DB the taxonomy migration ran
        // before these roots existed and skipped; this pass fills the tree in.
        $this->call(TaxonomySeeder::class);
        // The tractor works hang under these roots; same story.
        $this->call(TractorServiceSeeder::class);
    }
}
