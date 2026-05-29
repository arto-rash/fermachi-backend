<?php

namespace Database\Factories;

use App\Enums\TractorStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Tractor>
 */
class TractorFactory extends Factory
{
    public function definition(): array
    {
        // MTZ Belarus is by far the most common make in Azerbaijan / the CIS region.
        $make = fake()->randomElement([
            'MTZ Belarus', 'MTZ Belarus', 'MTZ Belarus', // weighted
            'YTO', 'John Deere', 'New Holland', 'Massey Ferguson', 'Mahindra', 'Kubota',
        ]);

        return [
            'owner_id' => User::factory(),
            'operator_id' => null,
            'name' => $make.' #'.fake()->numberBetween(100, 999),
            'make' => $make,
            'model' => fake()->bothify('??-####'),
            'year' => fake()->numberBetween(2008, 2026),
            'horsepower' => fake()->randomElement([35, 45, 55, 65, 75, 90, 120]),
            'registration_number' => strtoupper(fake()->unique()->bothify('##-??-###')),
            'status' => TractorStatus::Available->value,
            'hourly_rate' => fake()->randomFloat(2, 25, 100),
            'daily_rate' => fake()->randomFloat(2, 200, 700),
            'per_hectare_rate' => fake()->randomFloat(2, 35, 150),
            'current_lat' => fake()->latitude(38.4, 41.9),
            'current_lng' => fake()->longitude(44.8, 50.4),
            'service_radius_km' => fake()->randomElement([25, 50, 75, 100]),
            'description' => fake()->sentence(),
        ];
    }
}
