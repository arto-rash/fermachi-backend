<?php

namespace Database\Factories;

use App\Enums\BidKind;
use App\Models\Auction;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Bid>
 *
 * Raw history rows for display tests. Real bids should go through
 * AuctionEngine::placeBid so the auction's counters stay consistent.
 */
class BidFactory extends Factory
{
    public function definition(): array
    {
        return [
            'auction_id' => Auction::factory(),
            'bidder_id' => User::factory(),
            'alias_no' => 1,
            'amount' => 100,
            'max_amount' => 100,
            'kind' => BidKind::Bid->value,
            'created_at' => now(),
        ];
    }
}
