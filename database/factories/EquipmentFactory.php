<?php

namespace Database\Factories;

use App\Models\Equipment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Equipment>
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
            // Most tests want a tractor that can work; a real one starts
            // pending (EquipmentController) until an admin approves it.
            'approval_status' => 'approved',
        ];
    }

    /** Waiting for an admin, as a newly added tractor is. */
    public function pending(): static
    {
        return $this->state(['approval_status' => 'pending', 'reviewed_at' => null]);
    }
}
