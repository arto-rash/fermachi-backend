<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Payment>
 */
class PaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'booking_id' => Booking::factory(),
            'payer_id' => User::factory(),
            'amount' => fake()->randomFloat(2, 80, 2500),
            'currency' => 'AZN',
            'method' => fake()->randomElement(PaymentMethod::values()),
            'provider' => 'stub',
            'status' => PaymentStatus::Pending->value,
        ];
    }

    public function completed(): static
    {
        return $this->state([
            'status' => PaymentStatus::Completed->value,
            'processed_at' => now(),
        ]);
    }

    /** Captured into escrow, not yet released to the provider. */
    public function held(): static
    {
        return $this->state([
            'status' => PaymentStatus::Held->value,
        ]);
    }
}
