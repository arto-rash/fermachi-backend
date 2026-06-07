<?php

namespace Database\Factories;

use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\PriceUnit;
use App\Models\Category;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Listing>
 *
 * Defaults to a tractor rental (the platform's heritage). Use the rental()/
 * service()/goods() states for other categories.
 */
class ListingFactory extends Factory
{
    public function definition(): array
    {
        // MTZ Belarus is by far the most common make in Azerbaijan / the CIS region.
        $make = fake()->randomElement([
            'MTZ Belarus', 'MTZ Belarus', 'MTZ Belarus', // weighted
            'YTO', 'John Deere', 'New Holland', 'Massey Ferguson', 'Mahindra', 'Kubota',
        ]);

        return [
            'provider_id' => User::factory(),
            'operator_id' => null,
            'category_id' => Category::factory()->rental(),
            'type' => ListingType::Rental->value,
            'title' => $make.' '.fake()->bothify('??-####'),
            'description' => fake()->sentence(),
            'status' => ListingStatus::Available->value,
            'price' => fake()->randomFloat(2, 25, 100),
            'price_unit' => PriceUnit::PerHour->value,
            'currency' => 'AZN',
            'current_lat' => fake()->latitude(38.4, 41.9),
            'current_lng' => fake()->longitude(44.8, 50.4),
            'service_radius_km' => fake()->randomElement([25, 50, 75, 100]),
            'attributes' => [
                'make' => $make,
                'model' => fake()->bothify('??-####'),
                'year' => fake()->numberBetween(2008, 2026),
                'horsepower' => fake()->randomElement([35, 45, 55, 65, 75, 90, 120]),
                'registration_number' => strtoupper(fake()->bothify('##-??-###')),
            ],
        ];
    }

    public function rental(): static
    {
        return $this->state([
            'type' => ListingType::Rental->value,
            'category_id' => Category::factory()->rental(),
            'price_unit' => PriceUnit::PerHour->value,
        ]);
    }

    public function service(): static
    {
        return $this->state(fn () => [
            'type' => ListingType::Service->value,
            'category_id' => Category::factory()->service(),
            'title' => fake()->randomElement(['Aqronom məsləhəti', 'Torpaq analizi', 'İşçi briqadası']),
            'price' => fake()->randomFloat(2, 30, 200),
            'price_unit' => PriceUnit::PerHectare->value,
            'current_lat' => fake()->latitude(38.4, 41.9),
            'current_lng' => fake()->longitude(44.8, 50.4),
            'service_radius_km' => fake()->randomElement([25, 50, 75]),
            'quantity_available' => null,
            'unit' => null,
            'attributes' => [
                'crew_size' => fake()->numberBetween(1, 8),
                'skills' => fake()->randomElements(['agronomy', 'spraying', 'irrigation', 'soil'], 2),
            ],
        ]);
    }

    public function goods(): static
    {
        return $this->state(fn () => [
            'type' => ListingType::Goods->value,
            'category_id' => Category::factory()->goods(),
            'title' => fake()->randomElement(['Buğda toxumu', 'Azot gübrəsi', 'Heyvan yemi']),
            'price' => fake()->randomFloat(2, 1, 50),
            'price_unit' => PriceUnit::PerKg->value,
            'current_lat' => null,
            'current_lng' => null,
            'service_radius_km' => null,
            'quantity_available' => fake()->randomFloat(2, 50, 5000),
            'unit' => fake()->randomElement(['kg', 'ton', 'sack']),
            'attributes' => [
                'variety' => fake()->word(),
                'grade' => fake()->randomElement(['A', 'B']),
            ],
        ]);
    }
}
