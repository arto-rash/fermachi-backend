<?php

namespace Database\Factories;

use App\Enums\ApprovalStatus;
use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\PriceUnit;
use App\Enums\SaleMode;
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
    /** A self-hosted demo image URL appropriate for the listing type. */
    public static function seedImage(string $type): string
    {
        $pools = [
            'rental' => ['tractor-1.jpg', 'tractor-2.jpg', 'harvester-1.jpg', 'drone-1.jpg', 'irrigation-1.jpg'],
            'service' => ['service-1.jpg', 'service-2.jpg', 'irrigation-1.jpg', 'produce-1.jpg'],
            'goods' => ['produce-1.jpg', 'livestock-1.jpg', 'field-1.jpg'],
        ];
        $files = $pools[$type] ?? $pools['rental'];

        return rtrim((string) config('app.url'), '/').'/seed/'.fake()->randomElement($files);
    }

    public function definition(): array
    {
        // MTZ Belarus is by far the most common make in Azerbaijan / the CIS region.
        $make = fake()->randomElement([
            'MTZ Belarus', 'MTZ Belarus', 'MTZ Belarus', // weighted
            'YTO', 'John Deere', 'New Holland', 'Massey Ferguson', 'Mahindra', 'Kubota',
        ]);

        return [
            'provider_id' => User::factory(),
            'category_id' => Category::factory()->rental(),
            'type' => ListingType::Rental->value,
            'title' => $make.' '.fake()->bothify('??-####'),
            'description' => fake()->sentence(),
            'status' => ListingStatus::Available->value,
            'approval_status' => ApprovalStatus::Approved->value,
            'price' => fake()->randomFloat(2, 25, 100),
            'price_unit' => PriceUnit::PerHour->value,
            'currency' => 'AZN',
            'current_lat' => fake()->latitude(38.4, 41.9),
            'current_lng' => fake()->longitude(44.8, 50.4),
            'service_radius_km' => fake()->randomElement([25, 50, 75, 100]),
            'photo_url' => self::seedImage('rental'),
            'attributes' => [
                'make' => $make,
                'model' => fake()->bothify('??-####'),
                'year' => fake()->numberBetween(2008, 2026),
                'horsepower' => fake()->randomElement([35, 45, 55, 65, 75, 90, 120]),
                'registration_number' => strtoupper(fake()->bothify('##-??-###')),
            ],
        ];
    }

    /** A listing awaiting moderation (hidden from public discovery). */
    public function pending(): static
    {
        return $this->state(['approval_status' => ApprovalStatus::Pending->value]);
    }

    /**
     * An imported partner listing: no Fermachi provider, a link out instead of
     * a booking, and already approved (the partner moderates its own sellers).
     */
    public function external(string $source = 'tapagro'): static
    {
        return $this->state(fn () => [
            'source' => $source,
            'provider_id' => null,
            'external_id' => (string) fake()->unique()->numberBetween(1000, 999999),
            'external_url' => 'https://tapagro.az/mehsullar/mehsul-etraflisi/'.fake()->numberBetween(1000, 99999),
            'external_store_name' => fake()->company(),
            'approval_status' => ApprovalStatus::Approved->value,
            'synced_at' => now(),
        ]);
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
            'photo_url' => self::seedImage('service'),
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
            'unit' => fake()->randomElement(['kq', 'ton', 'kisə']),
            'photo_url' => self::seedImage('goods'),
            'attributes' => [
                'variety' => fake()->word(),
                'grade' => fake()->randomElement(['A', 'B']),
            ],
        ]);
    }

    /** A lot sold by auction: goods, no fixed price, approved and ready for a run. */
    public function auction(): static
    {
        return $this->goods()->state(fn () => [
            'sale_mode' => SaleMode::Auction->value,
            'title' => fake()->randomElement(['MTZ Belarus 80, 2012', 'Fındıq, 2 ton', 'Buğda, 5 ton']),
            'price' => null,
            'price_unit' => null,
            'quantity_available' => 1,
            'unit' => 'ədəd',
        ]);
    }
}
