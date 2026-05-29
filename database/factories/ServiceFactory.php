<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Service>
 */
class ServiceFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->unique()->randomElement(['Plowing', 'Harrowing', 'Planting', 'Spraying', 'Harvesting', 'Baling', 'Transport']);

        return [
            'name' => $name,
            'slug' => Str::slug($name),
            'description' => fake()->sentence(),
            'billing_unit' => fake()->randomElement(['per_hour', 'per_hectare', 'per_trip']),
            'suggested_rate' => fake()->randomFloat(2, 10, 80),
            'is_active' => true,
        ];
    }
}
