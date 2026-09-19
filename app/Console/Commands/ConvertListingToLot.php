<?php

namespace App\Console\Commands;

use App\Enums\AuctionStatus;
use App\Enums\ListingType;
use App\Enums\LotGrade;
use App\Enums\SaleMode;
use App\Models\Listing;
use App\Services\Auction\AuctionEngine;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Move a fixed-price listing into the auction.
 *
 * Discovery shows fixed-price listings only, so a lot lives in Hərrac and not
 * in the marketplace grid: a listing is one or the other, never both. Stock
 * first posted at a price by agreement gets converted here once an opening
 * figure is decided for it.
 */
class ConvertListingToLot extends Command
{
    protected $signature = 'listings:to-auction
        {ids* : Listing ids to convert}
        {--price= : The opening price, in whole manat}
        {--grade=parts : reparable, parts or scrap}
        {--duration=14 : Days the lot runs}
        {--dry-run : Show what would change and change nothing}';

    protected $description = 'Turn fixed-price listings into live auction lots';

    public function handle(AuctionEngine $engine): int
    {
        $price = (int) $this->option('price');
        if ($price < (int) config('marketplace.auction.min_starting_price', 5)) {
            $this->error('Pass --price, the opening figure in whole manat.');

            return self::FAILURE;
        }

        $grade = LotGrade::tryFrom((string) $this->option('grade'));
        if ($grade === null) {
            $this->error('Unknown --grade. Use: '.implode(', ', LotGrade::values()));

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $done = $skipped = 0;

        foreach ($this->argument('ids') as $id) {
            $listing = Listing::with('latestAuction')->find((int) $id);

            if ($listing === null) {
                $this->warn("  not found  #{$id}");
                $skipped++;

                continue;
            }
            // Only goods change hands; a rental or a service cannot be a lot.
            if ($listing->type !== ListingType::Goods) {
                $this->warn("  skip  #{$id} is not goods");
                $skipped++;

                continue;
            }
            if ($listing->latestAuction !== null) {
                $this->warn("  skip  #{$id} is already a lot");
                $skipped++;

                continue;
            }

            if ($dry) {
                $this->line(sprintf('  would  #%-6d %-34s %s %d AZN', $listing->id, mb_substr($listing->title, 0, 34), $grade->value, $price));
                $done++;

                continue;
            }

            $auction = DB::transaction(function () use ($listing, $grade, $price) {
                $listing->update([
                    'sale_mode' => SaleMode::Auction->value,
                    'lot_grade' => $grade->value,
                    // A lot carries no fixed price; the auction row holds the
                    // numbers, exactly as a lot created from scratch does.
                    'price' => null,
                    'price_unit' => null,
                ]);

                return $listing->auctions()->create([
                    'seller_id' => $listing->provider_id,
                    'status' => AuctionStatus::Draft->value,
                    'starting_price' => $price,
                    'duration_days' => (int) $this->option('duration'),
                ]);
            });

            $engine->start($auction);
            $auction->refresh();

            $this->line(sprintf('  lot   #%-6d %-34s %s until %s', $listing->id, mb_substr($listing->title, 0, 34), $auction->status->value, $auction->ends_at?->toDateString()));
            $done++;
        }

        $this->info(($dry ? 'Would convert ' : 'Converted ')."{$done}, skipped {$skipped}.");

        return self::SUCCESS;
    }
}
