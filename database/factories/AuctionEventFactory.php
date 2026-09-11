<?php

namespace Database\Factories;

use App\Enums\AuctionEventStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\AuctionEvent>
 *
 * A published sale two months out, which is the lead time the platform plans
 * around (config: marketplace.auction.event_lead_days).
 */
class AuctionEventFactory extends Factory
{
    public function definition(): array
    {
        $lead = (int) config('marketplace.auction.event_lead_days', 60);

        return [
            'title' => 'Texnika hərracı, '.fake()->randomElement(['Gəncə', 'Bakı', 'Şəki', 'Lənkəran']),
            'description' => 'İşlənmiş kənd təsərrüfatı texnikası hərracı.',
            'location' => fake()->randomElement(['Gəncə', 'Bakı', 'Şəki']),
            'status' => AuctionEventStatus::Scheduled->value,
            'starts_at' => now()->addDays($lead),
            'ends_at' => now()->addDays($lead)->addHours(2),
            'lot_interval_seconds' => 60,
        ];
    }

    /** Still being assembled: no countdown, no public page. */
    public function draft(): static
    {
        return $this->state(['status' => AuctionEventStatus::Draft->value]);
    }

    /** The sale day: the room is open and lots are closing. */
    public function live(): static
    {
        return $this->state(fn () => [
            'status' => AuctionEventStatus::Live->value,
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
        ]);
    }

    /** A sale that opens in `$days` days. */
    public function inDays(int $days): static
    {
        return $this->state(fn () => [
            'starts_at' => now()->addDays($days),
            'ends_at' => now()->addDays($days)->addHours(2),
        ]);
    }
}
