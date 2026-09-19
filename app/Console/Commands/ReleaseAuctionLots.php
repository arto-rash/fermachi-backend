<?php

namespace App\Console\Commands;

use App\Enums\AuctionStatus;
use App\Models\Auction;
use App\Models\Listing;
use App\Services\Auction\AuctionEngine;
use Illuminate\Console\Command;

/**
 * Open staged lots for bidding ahead of their scheduled date.
 *
 * Imported stock waits scheduled while its photographs are taken; this is the
 * other half of that. A lot with no picture is held back unless --force says
 * otherwise, because an unphotographed lot is the one thing a remote bidder
 * cannot judge at all.
 */
class ReleaseAuctionLots extends Command
{
    protected $signature = 'auctions:release
        {codes?* : MKT codes to open; omit with --all for every staged lot}
        {--all : Open every scheduled lot}
        {--force : Open lots that still have no photo}
        {--dry-run : List what would open and change nothing}';

    protected $description = 'Start scheduled auction lots now';

    public function handle(AuctionEngine $engine): int
    {
        $codes = $this->argument('codes');
        if ($codes === [] && ! $this->option('all')) {
            $this->error('Name some MKT codes, or pass --all.');

            return self::FAILURE;
        }

        $query = Auction::query()
            ->where('status', AuctionStatus::Scheduled->value)
            ->with('listing');

        if ($codes !== []) {
            $ids = Listing::query()->whereIn('attributes->mkt_code', $codes)->pluck('id');
            $query->whereIn('listing_id', $ids);
        }

        $lots = $query->get();
        if ($lots->isEmpty()) {
            $this->warn('Nothing scheduled matches.');

            return self::SUCCESS;
        }

        $dry = (bool) $this->option('dry-run');
        $opened = $held = 0;

        foreach ($lots as $lot) {
            $listing = $lot->listing;
            $code = $listing?->getAttribute('attributes')['mkt_code'] ?? "listing #{$lot->listing_id}";

            if (! $this->option('force') && empty($listing?->photos) && empty($listing?->photo_url)) {
                $this->line("  hold  {$code} (no photo yet)");
                $held++;

                continue;
            }

            if ($dry) {
                $this->line("  would open  {$code}");
                $opened++;

                continue;
            }

            // Bring the clock forward: the run is as long as it was always
            // going to be, it just starts today instead of on the stage date.
            $lot->starts_at = now();
            $lot->ends_at = now()->addDays((int) $lot->duration_days);
            $lot->original_ends_at = $lot->ends_at;
            $lot->save();

            if ($engine->goLive($lot)) {
                $this->line("  open  {$code} until {$lot->ends_at->toDateString()}");
                $opened++;
            } else {
                $this->warn("  failed {$code}");
            }
        }

        $this->info(($dry ? 'Would open ' : 'Opened ')."{$opened}, held {$held}.");

        return self::SUCCESS;
    }
}
