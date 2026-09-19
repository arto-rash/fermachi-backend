<?php

namespace App\Console\Commands;

use App\Enums\AuctionStatus;
use App\Models\Auction;
use App\Models\Listing;
use Illuminate\Console\Command;

/**
 * Re-price lots that have not been bid on.
 *
 * A sheet's asking prices and what a lot will actually open at are two
 * different numbers, and the second is usually decided after the stock is
 * already up. A lot with a bid is never touched: the opening figure is part of
 * what the bidder agreed to.
 */
class SetStartingPrice extends Command
{
    protected $signature = 'auctions:start-price
        {price : The new opening price, in whole manat}
        {codes?* : MKT codes to re-price; omit with --all for every open lot}
        {--all : Re-price every lot that is still open}
        {--except= : Comma-separated MKT codes to leave alone}
        {--dry-run : List what would change and change nothing}';

    protected $description = 'Set the opening price on lots nobody has bid on';

    public function handle(): int
    {
        $price = (int) $this->argument('price');
        $min = (int) config('marketplace.auction.min_starting_price', 5);
        $max = (int) config('marketplace.auction.max_amount', 9_999_999);
        if ($price < $min || $price > $max) {
            $this->error("The opening price must be between {$min} and {$max}.");

            return self::FAILURE;
        }

        $codes = $this->argument('codes');
        if ($codes === [] && ! $this->option('all')) {
            $this->error('Name some MKT codes, or pass --all.');

            return self::FAILURE;
        }

        $except = array_filter(array_map('trim', explode(',', (string) $this->option('except'))));

        $query = Auction::query()
            ->whereIn('status', [AuctionStatus::Draft->value, AuctionStatus::Scheduled->value, AuctionStatus::Live->value])
            ->with('listing');

        if ($codes !== []) {
            $query->whereIn('listing_id', Listing::query()->whereIn('attributes->mkt_code', $codes)->pluck('id'));
        }
        if ($except !== []) {
            $query->whereNotIn('listing_id', Listing::query()->whereIn('attributes->mkt_code', $except)->pluck('id'));
        }

        $dry = (bool) $this->option('dry-run');
        $changed = $skipped = 0;

        foreach ($query->get() as $lot) {
            $label = $lot->listing?->getAttribute('attributes')['mkt_code'] ?? "lot #{$lot->id}";

            if ($lot->bid_count > 0) {
                $this->line("  keep  {$label} (already bid on)");
                $skipped++;

                continue;
            }
            if ((int) $lot->starting_price === $price) {
                $skipped++;

                continue;
            }

            $this->line(sprintf('  %s %-10s %d -> %d AZN', $dry ? 'would' : 'set  ', $label, (int) $lot->starting_price, $price));
            if (! $dry) {
                $lot->update(['starting_price' => $price]);
            }
            $changed++;
        }

        $this->info(($dry ? 'Would re-price ' : 'Re-priced ')."{$changed}, left {$skipped}.");

        return self::SUCCESS;
    }
}
