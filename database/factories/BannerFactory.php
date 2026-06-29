<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Banner>
 */
class BannerFactory extends Factory
{
    public function definition(): array
    {
        $base = rtrim((string) config('app.url'), '/');

        return [
            'title' => fake()->randomElement(['Yaz kampaniyası', 'Traktor icarəsi', 'Gübrə endirimi']),
            'image_url' => $base.'/seed/'.fake()->randomElement(['field-1.jpg', 'tractor-1.jpg', 'harvester-1.jpg']),
            'link_url' => null,
            'is_active' => true,
            'sort_order' => 0,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
