<?php

namespace Database\Factories;

use App\Enums\ListingType;
use App\Enums\PriceUnit;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Category>
 */
class CategoryFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->unique()->words(2, true);

        return [
            'type' => ListingType::Rental->value,
            'name' => ucfirst($name),
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'default_price_unit' => PriceUnit::PerHour->value,
            'is_active' => true,
        ];
    }

    public function rental(): static
    {
        return $this->state([
            'type' => ListingType::Rental->value,
            'default_price_unit' => PriceUnit::PerHour->value,
        ]);
    }

    public function service(): static
    {
        return $this->state([
            'type' => ListingType::Service->value,
            'default_price_unit' => PriceUnit::PerHectare->value,
        ]);
    }

    public function goods(): static
    {
        return $this->state([
            'type' => ListingType::Goods->value,
            'default_price_unit' => PriceUnit::PerKg->value,
        ]);
    }
}
