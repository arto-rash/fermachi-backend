<?php

namespace Database\Factories;

use App\Enums\AuctionStatus;
use App\Models\Auction;
use App\Models\Listing;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Auction>
 *
 * Defaults to a live 7-day run on a fresh auction lot (goods listing with
 * sale_mode = auction) that started yesterday. Prices are whole manat.
 */
class AuctionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'listing_id' => Listing::factory()->auction(),
            'seller_id' => fn (array $attrs) => Listing::find($attrs['listing_id'])?->provider_id,
            'status' => AuctionStatus::Live->value,
            'starting_price' => 100,
            'reserve_price' => null,
            'duration_days' => 7,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(6),
            'original_ends_at' => now()->addDays(6),
        ];
    }

    public function configure(): static
    {
        // The factory's listing may have been created with its own provider;
        // keep seller_id in step with it unless the caller pinned one.
        return $this->afterMaking(function (Auction $auction) {
            if ($auction->seller_id === null) {
                $auction->seller_id = $auction->listing?->provider_id;
            }
        })->afterCreating(function (Auction $auction) {
            // A factory row bypasses AuctionEngine::start(), so it has to claim
            // its attempt here or the listing's counter would disagree with the
            // runs that exist and every cap test would be built on a lie.
            if ($auction->starts_at === null) {
                return;
            }
            $listing = $auction->listing;
            if ($listing === null) {
                return;
            }
            $listing->increment('auction_runs_used');
            $auction->forceFill(['run_no' => (int) $listing->refresh()->auction_runs_used])->save();
        });
    }

    /** Awaiting listing approval (no clock yet). */
    public function draft(): static
    {
        return $this->state([
            'status' => AuctionStatus::Draft->value,
            'starts_at' => null,
            'ends_at' => null,
            'original_ends_at' => null,
        ]);
    }

    public function scheduled(): static
    {
        return $this->state(fn () => [
            'status' => AuctionStatus::Scheduled->value,
            'scheduled_start_at' => now()->addDay(),
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(8),
            'original_ends_at' => now()->addDays(8),
        ]);
    }

    /** Live, closing in N minutes. */
    public function endingIn(int $minutes): static
    {
        return $this->state(fn () => [
            'ends_at' => now()->addMinutes($minutes),
            'original_ends_at' => now()->addMinutes($minutes),
        ]);
    }

    /** With a take-it-now price, offered until somebody bids. */
    public function withBuyNow(int $price): static
    {
        return $this->state(['buy_now_price' => $price]);
    }

    /** Filed into a sale: it closes in its numbered turn on the sale date. */
    public function inEvent(\App\Models\AuctionEvent $event, int $lotNumber = 1): static
    {
        return $this->state(fn () => [
            'event_id' => $event->id,
            'lot_number' => $lotNumber,
            'duration_days' => null,
            'starts_at' => now()->subDay(),
            'ends_at' => $event->closeTimeForLot($lotNumber),
            'original_ends_at' => $event->closeTimeForLot($lotNumber),
        ]);
    }

    /** Live, but its time has already passed (the sweeper has not run yet). */
    public function ended(): static
    {
        return $this->state(fn () => [
            'ends_at' => now()->subMinute(),
            'original_ends_at' => now()->subMinute(),
        ]);
    }

    public function withReserve(int $reserve): static
    {
        return $this->state(['reserve_price' => $reserve]);
    }
}
