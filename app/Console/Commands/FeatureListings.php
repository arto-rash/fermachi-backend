<?php

namespace App\Console\Commands;

use App\Models\Listing;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pin a curated front row, from a ranked list of listing ids.
 *
 * The judging happens outside the app: photos are measured and scored, then the
 * winners arrive here as ids in the order they should appear. Keeping the
 * ranking out of the command means a re-judge is a new file rather than a code
 * change, and the command stays something anyone can read.
 */
class FeatureListings extends Command
{
    protected $signature = 'listings:feature
        {file? : JSON file holding an array of listing ids, best first}
        {--clear : Unpin everything and stop}';

    protected $description = 'Pin a curated set of listings above the rest of the catalogue';

    public function handle(): int
    {
        $cleared = Listing::query()->whereNotNull('featured_rank')->update(['featured_rank' => null]);

        if ($this->option('clear')) {
            $this->info("Unpinned {$cleared}.");

            return self::SUCCESS;
        }

        $path = $this->argument('file');
        if ($path === null || ! is_readable($path)) {
            $this->error('Pass a readable JSON file of listing ids, or --clear.');

            return self::FAILURE;
        }

        $ids = json_decode((string) file_get_contents($path), true);
        if (! is_array($ids) || $ids === []) {
            $this->error('That file is not a non-empty JSON array of ids.');

            return self::FAILURE;
        }

        // One statement rather than a query per row. Both sides are cast to
        // int before they reach the SQL, so the case expression carries no
        // user-supplied text.
        $ranked = [];
        foreach (array_values($ids) as $i => $id) {
            $ranked[(int) $id] = $i + 1;
        }

        $cases = '';
        foreach ($ranked as $id => $rank) {
            $cases .= " when {$id} then {$rank}";
        }

        $updated = DB::table('listings')
            ->whereIn('id', array_keys($ranked))
            ->update([
                'featured_rank' => DB::raw("case id{$cases} end"),
                'updated_at' => now(),
            ]);

        $this->info("Unpinned {$cleared}, pinned {$updated}.");

        return self::SUCCESS;
    }
}
