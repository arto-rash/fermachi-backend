<?php

namespace Database\Seeders;

use App\Models\Sector;
use Illuminate\Database\Seeder;

/**
 * The production sectors a member can pick during registration. Names are the
 * Azerbaijani source; en/ru are mirrored client-side by `slug`. `icon` is a
 * Material Community Icons glyph the clients render (illustrated icon cards).
 * Idempotent — re-running only upserts.
 */
class SectorSeeder extends Seeder
{
    public function run(): void
    {
        $sectors = [
            ['slug' => 'crop-production', 'name' => 'Tarla bitkiləri', 'icon' => 'grain'],
            ['slug' => 'horticulture', 'name' => 'Tərəvəzçilik', 'icon' => 'carrot'],
            ['slug' => 'orchard', 'name' => 'Bağçılıq', 'icon' => 'food-apple'],
            ['slug' => 'viticulture', 'name' => 'Üzümçülük', 'icon' => 'fruit-grapes'],
            ['slug' => 'greenhouse', 'name' => 'İstixana', 'icon' => 'greenhouse'],
            ['slug' => 'floriculture', 'name' => 'Gülçülük', 'icon' => 'flower-tulip'],
            ['slug' => 'livestock', 'name' => 'Heyvandarlıq', 'icon' => 'cow'],
            ['slug' => 'dairy', 'name' => 'Südçülük', 'icon' => 'cheese'],
            ['slug' => 'poultry', 'name' => 'Quşçuluq', 'icon' => 'egg'],
            ['slug' => 'swine', 'name' => 'Donuzçuluq', 'icon' => 'pig-variant'],
            ['slug' => 'aquaculture', 'name' => 'Balıqçılıq', 'icon' => 'fish'],
            ['slug' => 'apiculture', 'name' => 'Arıçılıq', 'icon' => 'bee'],
            ['slug' => 'forestry', 'name' => 'Meşəçilik', 'icon' => 'pine-tree'],
        ];

        foreach ($sectors as $i => $sector) {
            Sector::updateOrCreate(
                ['slug' => $sector['slug']],
                $sector + ['sort_order' => $i + 1, 'is_active' => true],
            );
        }
    }
}
