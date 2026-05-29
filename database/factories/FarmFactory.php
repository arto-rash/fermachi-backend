<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Farm>
 */
class FarmFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->lastName().' Təsərrüfatı',
            'address' => fake()->streetAddress(),
            'region' => fake()->randomElement(UserFactory::AZ_REGIONS),
            'country' => 'AZ',
            'latitude' => fake()->latitude(38.4, 41.9),
            'longitude' => fake()->longitude(44.8, 50.4),
            'size_hectares' => fake()->randomFloat(2, 1, 200),
            'primary_crop' => fake()->randomElement([
                'buğda', 'arpa', 'pambıq', 'qarğıdalı', 'üzüm',
                'nar', 'fındıq', 'xurma', 'çay', 'tərəvəz',
                'kartof', 'şəkər çuğunduru',
            ]),
            'soil_type' => fake()->randomElement(['gilli', 'qumlu', 'gillicə', 'qarışıq']),
            'notes' => fake()->optional()->sentence(),
        ];
    }
}
