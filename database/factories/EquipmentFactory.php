<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Equipment>
 */
class EquipmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'category_id' => null,
            'type_other' => null,
            'name' => fake()->randomElement([
                'MTZ Belarus 1221.3', 'John Deere 6155M', 'New Holland T7',
                'Case IH Puma', 'Claas Arion 650',
            ]),
            'serial_number' => strtoupper(fake()->bothify('SN-####-???')),
            'tracking_status' => 'coming_soon',
            'is_active' => true,
        ];
    }
}
