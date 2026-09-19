<?php

namespace App\Console\Commands;

use App\Enums\LotGrade;
use App\Models\Listing;
use Illuminate\Console\Command;

/**
 * Re-grade imported lots by the seller's own code.
 *
 * A disposal sheet says what a machine is, rarely what state it is in, so
 * everything lands on one grade at import and the ones that are worth more
 * get moved up afterwards, by the code the seller reads off their own list.
 */
class SetLotGrade extends Command
{
    protected $signature = 'auctions:lot-grade
        {grade : reparable, parts or scrap}
        {codes* : MKT codes to re-grade}';

    protected $description = 'Change the lot grade on imported listings';

    public function handle(): int
    {
        $grade = LotGrade::tryFrom($this->argument('grade'));
        if ($grade === null) {
            $this->error('Unknown grade. Use: '.implode(', ', LotGrade::values()));

            return self::FAILURE;
        }

        $codes = $this->argument('codes');
        $listings = Listing::query()->whereIn('attributes->mkt_code', $codes)->get();

        $found = $listings->map(fn (Listing $l) => $l->getAttribute('attributes')['mkt_code'] ?? null)->filter()->all();
        foreach (array_diff($codes, $found) as $missing) {
            $this->warn("  not found  {$missing}");
        }

        foreach ($listings as $listing) {
            $listing->update(['lot_grade' => $grade->value]);
            $this->line(sprintf('  %-10s %s', $listing->getAttribute('attributes')['mkt_code'], $grade->value));
        }

        $this->info("Re-graded {$listings->count()}.");

        return self::SUCCESS;
    }
}
