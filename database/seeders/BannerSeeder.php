<?php

namespace Database\Seeders;

use App\Models\Banner;
use Illuminate\Database\Seeder;

class BannerSeeder extends Seeder
{
    public function run(): void
    {
        if (Banner::query()->exists()) {
            return;
        }

        $base = rtrim((string) config('app.url'), '/');

        $banners = [
            ['title' => 'Yaz kampaniyası başladı', 'image' => 'field-1.jpg', 'link' => '/discover', 'order' => 0],
            ['title' => 'Traktorunu icarəyə ver, qazan', 'image' => 'tractor-1.jpg', 'link' => '/listings/new', 'order' => 1],
            ['title' => 'Toxum və gübrədə endirim', 'image' => 'produce-1.jpg', 'link' => '/discover?type=goods', 'order' => 2],
        ];

        foreach ($banners as $b) {
            Banner::create([
                'title' => $b['title'],
                'image_url' => "$base/seed/{$b['image']}",
                'link_url' => $b['link'],
                'is_active' => true,
                'sort_order' => $b['order'],
            ]);
        }
    }
}
