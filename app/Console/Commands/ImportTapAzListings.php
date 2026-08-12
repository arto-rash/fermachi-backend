<?php

namespace App\Console\Commands;

use App\Enums\ListingSource;
use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\PartnerStore;
use App\Services\Tapagro\PhoneNormaliser;
use App\Services\TapAz\TapAzMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Import a reviewed tap.az shortlist from CSV.
 *
 * A file rather than a feed: the rows were filtered by hand against what
 * Fermachi actually carries, and the sellers' contact details are held on the
 * stated basis that each gave permission to be listed. That basis is written
 * onto every seller row, and `--expires` sets the date the numbers are dropped,
 * so a temporary listing arrangement stays temporary without anyone
 * remembering to end it. `tapaz:purge` ends it immediately.
 *
 * Expected columns: category, title, price, region, url, phone, reveal_status.
 */
class ImportTapAzListings extends Command
{
    protected $signature = 'tapaz:import
        {file : Path to the reviewed CSV}
        {--dry-run : Report what would change and write nothing}
        {--limit=0 : Stop after this many rows}
        {--expires= : Date the contact details are dropped (e.g. 2026-11-12)}
        {--consent=seller permission, recorded off-platform : Why we hold these numbers}';

    protected $description = 'Import a reviewed tap.az shortlist and its seller contacts';

    /** Columns a listing row owns and re-writes on every import. */
    private const OWNED = [
        'category_id', 'type', 'title', 'description', 'status', 'approval_status',
        'price', 'price_unit', 'currency', 'unit', 'photo_url', 'photos',
        'attributes', 'provider_id', 'external_url', 'external_store_name',
        'external_store_id', 'synced_at', 'updated_at',
    ];

    public function handle(TapAzMapper $mapper): int
    {
        $path = $this->argument('file');
        if (! is_readable($path)) {
            $this->error("Cannot read {$path}");

            return self::FAILURE;
        }

        $expires = $this->option('expires') ? now()->parse($this->option('expires')) : null;
        $limit = (int) $this->option('limit');
        $dry = (bool) $this->option('dry-run');

        $rows = $this->read($path);
        if ($rows === []) {
            $this->error('No rows found.');

            return self::FAILURE;
        }

        // One seller per distinct set of numbers. 82% of these sell a single
        // item, so this is mostly 1:1, but a dealer's several ads collapse onto
        // one seller and one reveal.
        $stores = [];
        $listings = [];
        $skipped = 0;

        foreach ($rows as $r) {
            if (($r['reveal_status'] ?? '') !== 'revealed') {
                $skipped++;
                continue;
            }

            $phones = PhoneNormaliser::parse($r['phone'] ?? null);
            $storeId = $phones === [] ? null : $this->storeKey($phones);

            $listing = $mapper->map($r, $storeId);
            if ($listing === null) {
                $skipped++;
                continue;
            }

            $listings[$listing['external_id']] = $listing + ['created_at' => now()];

            if ($storeId !== null && ! isset($stores[$storeId])) {
                $stores[$storeId] = [
                    'source' => ListingSource::TapAz->value,
                    'external_id' => $storeId,
                    'name' => '',
                    'phones' => $phones,
                    'email' => null,
                    'website' => null,
                    'address' => null,
                    'delivery_cities' => [],
                    'logo_url' => null,
                    'synced_at' => now(),
                    'consent_basis' => $this->option('consent'),
                    'consent_recorded_at' => now(),
                    'contact_expires_at' => $expires,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if ($limit > 0 && count($listings) >= $limit) {
                break;
            }
        }

        $this->line(sprintf(
            '%d listings, %d sellers, %d skipped%s',
            count($listings), count($stores), $skipped, $dry ? '  (dry run)' : '',
        ));

        if ($dry) {
            $this->report($listings);

            return self::SUCCESS;
        }

        DB::transaction(function () use ($listings, $stores) {
            foreach (array_chunk($stores, 200) as $chunk) {
                PartnerStore::query()->upsert(
                    array_map(fn (array $s) => $this->encode($s), $chunk),
                    ['source', 'external_id'],
                    ['phones', 'synced_at', 'consent_basis', 'consent_recorded_at',
                        'contact_expires_at', 'updated_at'],
                );
            }

            foreach (array_chunk($listings, 500) as $chunk) {
                Listing::query()->upsert(
                    array_map(fn (array $l) => $this->encode($l), $chunk),
                    ['source', 'external_id'],
                    self::OWNED,
                );
            }

            // Anything previously imported that is no longer in the file is
            // hidden rather than deleted, so a short file can never wipe the
            // catalogue and a returning ad keeps its id.
            Listing::query()
                ->where('source', ListingSource::TapAz->value)
                ->whereNotIn('external_id', array_keys($listings))
                ->update(['status' => ListingStatus::Inactive->value]);
        });

        $this->info('Imported.');
        $this->report($listings);

        return self::SUCCESS;
    }

    /** @return array<int, array<string, mixed>> */
    private function read(string $path): array
    {
        $fh = fopen($path, 'r');
        $header = fgetcsv($fh) ?: [];
        // Excel writes a BOM; it would otherwise become part of the first name.
        $header[0] = preg_replace('/^\x{FEFF}/u', '', (string) ($header[0] ?? ''));

        $rows = [];
        while (($line = fgetcsv($fh)) !== false) {
            if (count($line) !== count($header)) {
                continue;
            }
            $rows[] = array_combine($header, $line);
        }
        fclose($fh);

        return $rows;
    }

    /**
     * A stable id for a set of numbers, so re-importing the same seller updates
     * one row rather than making another.
     *
     * @param  array<int, array{raw: string, e164: ?string}>  $phones
     */
    private function storeKey(array $phones): string
    {
        $keys = array_map(fn (array $p) => $p['e164'] ?? $p['raw'], $phones);
        sort($keys);

        return substr(sha1(implode(',', $keys)), 0, 20);
    }

    /** @param array<string, mixed> $row */
    private function encode(array $row): array
    {
        foreach ($row as $k => $v) {
            if (is_array($v)) {
                $row[$k] = json_encode($v, JSON_UNESCAPED_UNICODE);
            }
        }

        return $row;
    }

    /** @param array<string, array<string, mixed>> $listings */
    private function report(array $listings): void
    {
        $names = \App\Models\Category::query()->pluck('slug', 'id');
        $counts = [];
        foreach ($listings as $l) {
            $slug = $names[$l['category_id']] ?? '?';
            $counts[$slug] = ($counts[$slug] ?? 0) + 1;
        }
        arsort($counts);

        $this->table(['category', 'listings'], array_map(
            fn ($k, $v) => [$k, $v],
            array_keys($counts),
            $counts,
        ));
    }
}
