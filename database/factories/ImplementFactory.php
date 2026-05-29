<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Implement>
 */
class ImplementFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->unique()->randomElement([
            'Mouldboard Plow', 'Disc Harrow', 'Seed Drill', 'Planter',
            'Sprayer', 'Combine Header', 'Hay Baler', 'Trailer',
        ]);

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'category' => fake()->randomElement(['tillage', 'seeding', 'harvest', 'transport', 'spraying']),
            'description' => fake()->sentence(),
        ];
    }
}
