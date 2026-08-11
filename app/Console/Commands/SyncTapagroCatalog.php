<?php

namespace App\Console\Commands;

use App\Enums\ListingSource;
use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\PartnerStore;
use App\Services\Tapagro\TapagroClient;
use App\Services\Tapagro\TapagroMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pulls tapagro.az's public catalogue into `listings` as referral-only rows.
 *
 * Two passes, deliberately separate:
 *
 * - the list pass walks every page of both feeds and upserts the card-level
 *   fields. That's ~180 requests and everything a card needs;
 * - `--details` enriches N rows with description, unit and specs, one request
 *   per product. Never run over the whole catalogue in one go - it would be
 *   17k requests at their expense for data most members never open.
 *
 * Products that vanish from the feed are marked `inactive`, never deleted, so a
 * bad upstream day can't wipe the catalogue and a returning product keeps its id.
 */
class SyncTapagroCatalog extends Command
{
    protected $signature = 'tapagro:sync
        {--check : Make one request and report whether their API is reachable, then stop}
        {--dry-run : Map everything and report, write nothing}
        {--limit=0 : Stop after this many products (0 = the whole catalogue)}
        {--details : Instead of the list pass, enrich existing rows from their detail endpoint}
        {--stores : Instead of the list pass, refresh the sellers and their contact details}
        {--chunk=200 : How many rows the --details pass enriches per run}';

    protected $description = 'Import the tapagro.az catalogue as referral-only listings';

    public function handle(TapagroClient $client, TapagroMapper $mapper): int
    {
        if (! config('marketplace.tapagro.enabled')) {
            $this->warn('Tapagro sync is disabled (TAPAGRO_ENABLED=false).');

            return self::SUCCESS;
        }

        if ($this->option('check')) {
            return $this->check($client);
        }

        if ($this->option('stores')) {
            return $this->importStores($client, $mapper);
        }

        return $this->option('details')
            ? $this->enrich($client, $mapper)
            : $this->importFeeds($client, $mapper);
    }

    /**
     * Refresh the sellers behind the catalogue, with the contact details the
     * reveal endpoint serves.
     *
     * Keyed on the seller, not the product: 17.7k listings come from ~467
     * sellers, so this is 467 requests rather than 17.7k, and a seller changing
     * their number is one row to rewrite.
     */
    private function importStores(TapagroClient $client, TapagroMapper $mapper): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $size = (int) config('marketplace.tapagro.page_size', 100);

        $page = 0;
        $pages = 1;
        $ids = [];

        do {
            $result = $this->fetchPage(fn (int $p) => $client->stores($p, $size), $page, 'stores');
            if ($result === null) {
                $this->error('Aborting; sellers already stored are left as they are.');

                return self::FAILURE;
            }
            if ($page === 0) {
                $this->info("Tapagro sellers: {$result['totalElements']} across ".max($result['totalPages'], 1).' pages.');
            }
            $pages = max($result['totalPages'], 1);
            foreach ($result['content'] as $row) {
                $ids[] = (string) $row['id'];
            }
            $page++;
        } while ($page < $pages);

        $saved = 0;
        $withContact = 0;
        $failures = 0;

        foreach ($ids as $id) {
            try {
                $detail = $client->store($id);
                $failures = 0;
            } catch (Throwable $e) {
                $this->error("Seller {$id} failed: {$e->getMessage()}");
                // Their API being down is one problem, not 467 of them.
                if (++$failures >= 3) {
                    $this->error('Three consecutive failures; stopping.');

                    break;
                }

                continue;
            }

            if ($detail === null) {
                continue;
            }

            $row = $mapper->mapStore($detail);
            if (! empty($row['phones']) || filled($row['email']) || filled($row['website'])) {
                $withContact++;
            }

            if (! $dryRun) {
                PartnerStore::query()->updateOrCreate(
                    ['source' => $row['source'], 'external_id' => $row['external_id']],
                    $row,
                );
            }
            $saved++;
        }

        $this->table(['metric', 'value'], [
            ['sellers seen', count($ids)],
            ['saved', $saved],
            ['with reachable contact', $withContact],
            ['mode', $dryRun ? 'dry run, nothing written' : 'written'],
        ]);

        return self::SUCCESS;
    }

    /**
     * Can we actually reach them from this host? Worth its own flag: they
     * refuse some hosting ranges outright, and finding that out from a failed
     * 03:00 run is a slow way to learn it.
     */
    private function check(TapagroClient $client): int
    {
        $proxy = config('marketplace.tapagro.proxy');
        $this->line('Proxy: '.($proxy ? preg_replace('#://[^@/]+@#', '://<credentials>@', (string) $proxy) : 'none (direct connection)'));

        $result = $client->check();

        if ($result['ok']) {
            $this->info("Tapagro is reachable: {$result['detail']}");

            return self::SUCCESS;
        }

        $this->error("Tapagro is NOT reachable: {$result['detail']}");
        $this->line('If this host is blocked upstream, set TAPAGRO_PROXY to a host they answer.');

        return self::FAILURE;
    }

    private function importFeeds(TapagroClient $client, TapagroMapper $mapper): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = (int) $this->option('limit');
        $size = (int) config('marketplace.tapagro.page_size', 100);

        $seen = [];
        $stats = ['upserted' => 0, 'skipped' => 0];
        $unmapped = [];

        foreach ([
            ['products', fn (int $p) => $client->products($p, $size), fn (array $i) => $mapper->mapProduct($i)],
            ['farmer products', fn (int $p) => $client->farmerProducts($p, $size), fn (array $i) => $mapper->mapFarmerProduct($i)],
        ] as [$label, $fetch, $map]) {
            $page = 0;
            $pages = 1;

            do {
                $result = $this->fetchPage($fetch, $page, $label);

                if ($result === null) {
                    // Bail out without touching what we already have. Crucially
                    // deactivateVanished() never runs on this path: a network
                    // blip halfway through must not read as "the other 9k
                    // products were withdrawn" and hide the catalogue.
                    if (! $dryRun) {
                        $this->flush(); // keep the pages we did fetch
                    }
                    $this->error('Aborting; already-synced rows are left as they are.');

                    return self::FAILURE;
                }

                $pages = max($result['totalPages'], 1);
                if ($page === 0) {
                    $this->info("Tapagro {$label}: {$result['totalElements']} items across {$pages} pages.");
                }

                foreach ($result['content'] as $item) {
                    $row = $map($item);

                    if ($row === null) {
                        $stats['skipped']++;
                        $key = data_get($item, 'subcategory.id').' '.data_get($item, 'subcategory.name');
                        $unmapped[$key] = ($unmapped[$key] ?? 0) + 1;

                        continue;
                    }

                    $seen[] = $row['external_id'];
                    $stats['upserted']++;

                    if (! $dryRun) {
                        $this->upsert($row);
                    }

                    if ($limit > 0 && $stats['upserted'] >= $limit) {
                        break 3; // out of the page, the feed and the feed list
                    }
                }

                $page++;
            } while ($page < $pages);
        }

        if (! $dryRun) {
            $this->flush(); // whatever the last partial batch holds
        }

        $this->table(
            ['metric', 'value'],
            [
                ['upserted', $stats['upserted']],
                ['skipped (no category mapping)', $stats['skipped']],
                ['mode', $dryRun ? 'dry run, nothing written' : 'written'],
            ]
        );

        if ($unmapped !== []) {
            $this->warn('Unmapped Tapagro categories (add them to TapagroMapper::CATEGORY_MAP):');
            foreach ($unmapped as $key => $count) {
                $this->line("  {$key}: {$count}");
            }
        }

        if (! $dryRun && $limit === 0) {
            $this->deactivateVanished($seen);
        }

        return self::SUCCESS;
    }

    /**
     * One page, with a patient retry. The client already retries inside a
     * request; this covers the longer outages (a DNS blip took out a mid-run
     * page during development) where waiting a few seconds is what fixes it.
     *
     * @param  callable(int): array{content: array<int, array<string, mixed>>, totalPages: int, totalElements: int}  $fetch
     * @return array{content: array<int, array<string, mixed>>, totalPages: int, totalElements: int}|null  null once the page is genuinely unreachable
     */
    private function fetchPage(callable $fetch, int $page, string $label): ?array
    {
        foreach ((array) config('marketplace.tapagro.retry_waits', [0, 3, 10]) as $attempt => $wait) {
            if ($wait > 0) {
                sleep($wait);
            }

            try {
                return $fetch($page);
            } catch (Throwable $e) {
                $this->warn("Tapagro {$label} page {$page} attempt ".($attempt + 1)." failed: {$e->getMessage()}");
            }
        }

        return null;
    }

    /**
     * Rows waiting to be written, flushed in batches.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $buffer = [];

    /** Rows per INSERT ... ON CONFLICT. */
    private const BATCH = 500;

    /**
     * Columns the importer owns. Everything absent here survives a re-sync,
     * which is what keeps `premium_until` and any admin moderation from being
     * undone every night.
     */
    private const OWNED = [
        'category_id', 'type', 'title', 'description', 'status', 'approval_status',
        'price', 'price_unit', 'currency', 'unit', 'photo_url', 'photos',
        'attributes', 'provider_id', 'external_url', 'external_store_name',
        'external_store_id', 'synced_at', 'updated_at',
    ];

    /** Every column a batched row carries: OWNED plus what identifies and dates it. */
    private const COLUMNS = [
        'source', 'external_id', ...self::OWNED, 'created_at',
    ];

    /**
     * Queue a row for the next batch.
     *
     * Batched rather than a row-at-a-time updateOrCreate: that was two round
     * trips per product, ~35k for a full run, which is slow locally and openly
     * fragile when the database is on the far end of an SSH tunnel. One
     * statement per 500 rows is ~36 for the whole catalogue.
     *
     * @param  array<string, mixed>  $row
     */
    private function upsert(array $row): void
    {
        $now = now();
        // upsert() writes through the query builder, so casts don't apply and
        // timestamps aren't filled in for us.
        $row['photos'] = json_encode(array_values($row['photos'] ?? []));
        $row['attributes'] = json_encode((object) ($row['attributes'] ?? []));
        $row['created_at'] = $now;
        $row['updated_at'] = $now;

        // A multi-row upsert is one INSERT, so every row must carry the same
        // columns in the same order. The two feeds don't produce identical
        // shapes - farmer products have no store - and mixing them in one batch
        // failed with "VALUES lists must all be the same length". Normalising
        // here keeps that impossible however the mappers drift.
        $normalised = [];
        foreach (self::COLUMNS as $column) {
            $normalised[$column] = $row[$column] ?? null;
        }

        $this->buffer[] = $normalised;

        if (count($this->buffer) >= self::BATCH) {
            $this->flush();
        }
    }

    /** Write the pending batch. Conflicts on (source, external_id) update in place. */
    private function flush(): void
    {
        if ($this->buffer === []) {
            return;
        }

        Listing::query()->upsert($this->buffer, ['source', 'external_id'], self::OWNED);
        $this->buffer = [];
    }

    /**
     * Anything we didn't see this run is hidden rather than deleted: discovery
     * only returns `available`, so an inactive row disappears from the feed but
     * keeps its id, category and any links pointing at it.
     *
     * @param  array<int, string>  $seen
     */
    private function deactivateVanished(array $seen): void
    {
        $stale = Listing::query()
            ->where('source', ListingSource::Tapagro->value)
            ->where('status', '!=', ListingStatus::Inactive->value)
            ->whereNotIn('external_id', $seen)
            ->count();

        if ($stale === 0) {
            $this->info('No stale Tapagro listings.');

            return;
        }

        // Chunked: whereNotIn with 17k bindings is fine in Postgres, but the
        // update itself is worth keeping off one long transaction.
        DB::transaction(function () use ($seen) {
            Listing::query()
                ->where('source', ListingSource::Tapagro->value)
                ->where('status', '!=', ListingStatus::Inactive->value)
                ->whereNotIn('external_id', $seen)
                ->update(['status' => ListingStatus::Inactive->value, 'synced_at' => now()]);
        });

        $this->info("Marked {$stale} vanished Tapagro listings inactive.");
    }

    /**
     * Fill in description/unit/specs for rows whose detail we've never fetched
     * or last fetched a while ago. Rate-limited by --chunk on purpose.
     */
    private function enrich(TapagroClient $client, TapagroMapper $mapper): int
    {
        $chunk = max((int) $this->option('chunk'), 1);
        $dryRun = (bool) $this->option('dry-run');
        $ttl = (int) config('marketplace.tapagro.detail_ttl_hours', 24);

        $rows = Listing::query()
            ->where('source', ListingSource::Tapagro->value)
            // Farmer products have no detail endpoint of this shape.
            ->where('external_id', 'not like', 'farmer-%')
            ->where(fn ($q) => $q->whereNull('description')->orWhere('synced_at', '<', now()->subHours($ttl)))
            ->orderBy('synced_at')
            ->limit($chunk)
            ->get();

        if ($rows->isEmpty()) {
            $this->info('Nothing to enrich.');

            return self::SUCCESS;
        }

        $done = 0;
        $gone = 0;
        $failures = 0;

        foreach ($rows as $listing) {
            try {
                $detail = $client->product($listing->external_id);
                $failures = 0;
            } catch (Throwable $e) {
                $this->error("Detail {$listing->external_id} failed: {$e->getMessage()}");

                // Their API being unreachable is one problem, not N. Without
                // this the hourly pass spends an hour timing out 200 times over
                // and logging 200 copies of the same outage.
                if (++$failures >= 3) {
                    $this->error('Three consecutive failures; giving up until the next run.');

                    break;
                }

                continue;
            }

            if ($detail === null) {
                // Withdrawn upstream. Hide it, same as the list pass would.
                if (! $dryRun) {
                    $listing->update(['status' => ListingStatus::Inactive->value, 'synced_at' => now()]);
                }
                $gone++;

                continue;
            }

            $row = $mapper->mapProduct($detail + ['id' => $listing->external_id]);
            if ($row === null) {
                continue;
            }

            if (! $dryRun) {
                $listing->update($row);
            }
            $done++;
        }

        $this->info("Enriched {$done} listings".($gone ? ", hid {$gone} withdrawn upstream" : '').($dryRun ? ' (dry run)' : '').'.');

        return self::SUCCESS;
    }
}
