<?php

namespace Database\Seeders;

use App\Models\Implement;
use App\Models\Service;
use Illuminate\Database\Seeder;

class CatalogSeeder extends Seeder
{
    public function run(): void
    {
        // Display names are Azerbaijani; slugs stay English so they remain stable API keys.
        $services = [
            ['slug' => 'plowing',    'name' => 'Şumlama',     'billing_unit' => 'per_hectare', 'suggested_rate' => 75.00, 'description' => 'Torpağın əsas şumlanması.'],
            ['slug' => 'harrowing',  'name' => 'Malalama',    'billing_unit' => 'per_hectare', 'suggested_rate' => 50.00, 'description' => 'Şumdan sonra torpağın hamarlanması.'],
            ['slug' => 'planting',   'name' => 'Səpin',       'billing_unit' => 'per_hectare', 'suggested_rate' => 60.00, 'description' => 'Toxum səpini və əkin.'],
            ['slug' => 'spraying',   'name' => 'Çiləmə',      'billing_unit' => 'per_hectare', 'suggested_rate' => 35.00, 'description' => 'Gübrə və ya pestisidlərlə çiləmə.'],
            ['slug' => 'harvesting', 'name' => 'Məhsul yığımı','billing_unit' => 'per_hour',   'suggested_rate' => 95.00, 'description' => 'Biçərdöyənlə məhsul yığımı.'],
            ['slug' => 'baling',     'name' => 'Tayqayırma',  'billing_unit' => 'per_hour',    'suggested_rate' => 70.00, 'description' => 'Ot və saman tayalarının hazırlanması.'],
            ['slug' => 'transport',  'name' => 'Daşınma',     'billing_unit' => 'per_trip',    'suggested_rate' => 45.00, 'description' => 'Məhsulun nəql edilməsi.'],
        ];

        foreach ($services as $svc) {
            Service::updateOrCreate(
                ['slug' => $svc['slug']],
                $svc + ['is_active' => true],
            );
        }

        $implements = [
            ['slug' => 'mouldboard-plow', 'name' => 'Kotan',              'category' => 'tillage',  'description' => 'Əsas şum üçün kotan.'],
            ['slug' => 'disc-harrow',     'name' => 'Diskli mala',        'category' => 'tillage',  'description' => 'Torpağın üst qatının yumşaldılması üçün.'],
            ['slug' => 'seed-drill',      'name' => 'Toxumsəpən',         'category' => 'seeding',  'description' => 'Dənli bitkilərin səpini üçün.'],
            ['slug' => 'planter',         'name' => 'Əkici',              'category' => 'seeding',  'description' => 'Cərgəli əkin üçün maşın.'],
            ['slug' => 'boom-sprayer',    'name' => 'Çiləyici',           'category' => 'spraying', 'description' => 'Geniş zolaqlı çiləmə üçün.'],
            ['slug' => 'combine-header',  'name' => 'Biçərdöyən başlığı', 'category' => 'harvest',  'description' => 'Dənli bitkilərin biçilməsi üçün.'],
            ['slug' => 'hay-baler',       'name' => 'Ot presi',           'category' => 'harvest',  'description' => 'Ot tayalarının presləməsi üçün.'],
            ['slug' => 'tipping-trailer', 'name' => 'Yük arabası',        'category' => 'transport','description' => 'Məhsulun daşınması üçün qaldırılan arabası.'],
        ];

        foreach ($implements as $imp) {
            Implement::updateOrCreate(
                ['slug' => $imp['slug']],
                $imp,
            );
        }
    }
}
