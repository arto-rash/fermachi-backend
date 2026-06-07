<?php

namespace Database\Factories;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Models\Listing;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Booking>
 */
class BookingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'kind' => BookingKind::Booking->value,
            'customer_id' => User::factory(),
            'listing_id' => Listing::factory(),
            'status' => BookingStatus::Pending->value,
            'requested_at' => now(),
            'scheduled_for' => now()->addDays(fake()->numberBetween(1, 14)),
            'estimated_hectares' => fake()->randomFloat(2, 1, 30),
            'estimated_hours' => fake()->numberBetween(2, 12),
            'quoted_price' => fake()->randomFloat(2, 80, 2500),
            'currency' => 'AZN',
            'notes' => fake()->optional()->sentence(),
        ];
    }

    public function accepted(): static
    {
        return $this->state(['status' => BookingStatus::Accepted->value]);
    }

    public function completed(): static
    {
        return $this->state([
            'status' => BookingStatus::Completed->value,
            'started_at' => now()->subDays(2),
            'completed_at' => now()->subDay(),
            'actual_hectares' => fake()->randomFloat(2, 1, 30),
            'actual_hours' => fake()->numberBetween(2, 12),
            'final_price' => fake()->randomFloat(2, 80, 2500),
        ]);
    }

    public function cancelled(): static
    {
        return $this->state([
            'status' => BookingStatus::Cancelled->value,
            'cancelled_at' => now()->subHour(),
            'cancellation_reason' => 'Hava şəraiti uyğun deyildi',
        ]);
    }

    /**
     * A goods purchase — quantity-based, no scheduling or operator.
     */
    public function order(): static
    {
        return $this->state(fn () => [
            'kind' => BookingKind::Order->value,
            'listing_id' => Listing::factory()->goods(),
            'scheduled_for' => null,
            'operator_id' => null,
            'estimated_hectares' => null,
            'estimated_hours' => null,
            'quantity' => fake()->randomFloat(2, 1, 100),
            'unit_price' => fake()->randomFloat(2, 1, 50),
        ]);
    }
}
