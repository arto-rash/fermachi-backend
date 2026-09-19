<?php

namespace App\Console\Commands;

use App\Actions\Listings\CreateListing;
use App\Enums\ListingType;
use App\Enums\LotGrade;
use App\Enums\SaleMode;
use App\Enums\UserRole;
use App\Models\Listing;
use App\Models\User;
use App\Support\HouseSeller;
use Illuminate\Console\Command;

/**
 * Load a disposal sheet (the seller's own inventory list, transcribed to CSV)
 * as auction lots under Fermachi's house account.
 *
 * Re-runnable on purpose: sheets arrive a page at a time, so a row whose
 * `mkt_code` is already on a listing is skipped rather than duplicated. That
 * makes "append the new page and run it again" the whole workflow.
 *
 * Lots are created scheduled, not live, because the photographs follow the
 * paperwork by days. `auctions:release` opens them when the pictures are in.
 */
class ImportAuctionSheet extends Command
{
    protected $signature = 'auctions:import-sheet
        {file : CSV with mkt_code,barcode,year,model,note,unit,price}
        {--category=67 : Category id the lots are filed under}
        {--grade=parts : Lot grade for rows the sheet does not mark}
        {--duration=14 : Days each lot runs once it opens}
        {--start-in-days=30 : Days until bidding opens; 0 opens it now}
        {--seller= : Provider user id; omit to list under the house account}
        {--dry-run : Show what would be created and write nothing}';

    protected $description = 'Create auction lots from a transcribed disposal sheet';

    public function handle(CreateListing $create): int
    {
        $rows = $this->read($this->argument('file'));
        if ($rows === null) {
            return self::FAILURE;
        }

        $admin = User::role(UserRole::Admin->value)->orderBy('id')->first();
        if ($admin === null) {
            $this->error('No admin account to post as.');

            return self::FAILURE;
        }

        $seller = $this->option('seller')
            ? User::find((int) $this->option('seller'))
            : HouseSeller::user();
        if ($seller === null) {
            $this->error('No seller: pass --seller, or run the house-account migration.');

            return self::FAILURE;
        }

        $grade = LotGrade::tryFrom((string) $this->option('grade'));
        if ($grade === null) {
            $this->error('Unknown --grade. Use: '.implode(', ', LotGrade::values()));

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $days = (int) $this->option('start-in-days');
        $startAt = $days > 0 ? now()->addDays($days) : null;

        $this->line(sprintf(
            '%d row(s) -> %s, %s, %s',
            count($rows),
            $seller->name,
            $startAt ? 'opens '.$startAt->toDateString() : 'opens now',
            $dry ? 'DRY RUN' : 'writing',
        ));

        $made = $skipped = 0;
        foreach ($rows as $i => $row) {
            $code = $row['mkt_code'];
            if (Listing::query()->where('attributes->mkt_code', $code)->exists()) {
                $this->line("  skip  {$code} (already listed)");
                $skipped++;

                continue;
            }

            $lot = $this->lot($row, $grade);
            if ($dry) {
                $this->line(sprintf(
                    '  would  %-10s %-34s %s %5d AZN',
                    $code, $lot['title'], $lot['lot_grade'], $row['price'],
                ));
                $made++;

                continue;
            }

            $listing = $create(
                seller: $seller,
                data: $lot,
                auctionParams: [
                    'starting_price' => $row['price'],
                    'duration_days' => (int) $this->option('duration'),
                    'scheduled_start_at' => $startAt,
                ],
                approvedBy: $admin,
            );

            $this->line(sprintf(
                '  made   %-10s listing #%-5d lot #%-5d %s',
                $code, $listing->id, $listing->latestAuction->id, $listing->latestAuction->status->value,
            ));
            $made++;
            unset($i);
        }

        $this->info(($dry ? 'Would create ' : 'Created ')."{$made}, skipped {$skipped}.");

        return self::SUCCESS;
    }

    /**
     * One lot's listing fields. A row the sheet marks "metallom" is metal by
     * weight whatever the default grade is, and says so in its own title:
     * the price on such a row is per tonne, not for the machine.
     */
    private function lot(array $row, LotGrade $default): array
    {
        $scrap = $row['note'] !== '' && str_contains(mb_strtolower($row['note']), 'metallom');
        [$make, $model] = $this->split($row['model']);

        $title = $scrap
            ? sprintf('%s, metallom (1 %s)', $row['model'], $row['unit'])
            : ($row['year'] !== null ? sprintf('%s (%d)', $row['model'], $row['year']) : $row['model']);

        $description = $scrap
            ? sprintf('%s, metal kimi satılır. Göstərilən qiymət 1 %s üçündür.', $row['model'], $row['unit'])
            : ($row['year'] !== null
                ? sprintf('%s. Buraxılış ili %d.', $row['model'], $row['year'])
                : $row['model'].'.');

        return [
            'category_id' => (int) $this->option('category'),
            'type' => ListingType::Goods->value,
            'sale_mode' => SaleMode::Auction->value,
            'lot_grade' => ($scrap ? LotGrade::Scrap : $default)->value,
            'title' => mb_substr($title, 0, 120),
            'description' => $description,
            'currency' => 'AZN',
            'quantity_available' => 1,
            'unit' => $row['unit'],
            'attributes' => array_filter([
                'make' => $make,
                'model' => $model,
                'year' => $row['year'],
                // The seller's own two references. Neither is the machine's
                // serial number, so neither is filed as one.
                'mkt_code' => $row['mkt_code'],
                'barcode' => $row['barcode'],
            ], fn ($v) => $v !== null && $v !== ''),
        ];
    }

    /** "MTZ 1221" -> make MTZ, model 1221. A one-word entry is all make. */
    private function split(string $model): array
    {
        $parts = preg_split('/\s+/', trim($model), 2);

        return [$parts[0] ?? $model, $parts[1] ?? ''];
    }

    /**
     * Read the sheet. Blank lines and `#` comments are ignored so the file can
     * carry notes about where a page came from.
     *
     * @return list<array<string, mixed>>|null Null when the file is unusable.
     */
    private function read(string $path): ?array
    {
        if (! is_readable($path)) {
            $this->error("Cannot read {$path}");

            return null;
        }

        $lines = array_values(array_filter(
            array_map('trim', file($path, FILE_IGNORE_NEW_LINES)),
            fn ($l) => $l !== '' && ! str_starts_with($l, '#'),
        ));

        $header = str_getcsv((string) array_shift($lines), escape: '\\');
        $want = ['mkt_code', 'barcode', 'year', 'model', 'note', 'unit', 'price'];
        if ($header !== $want) {
            $this->error('Header must be: '.implode(',', $want));

            return null;
        }

        $rows = [];
        $seen = [];
        foreach ($lines as $n => $line) {
            $row = array_combine($want, array_pad(str_getcsv($line, escape: '\\'), count($want), ''));
            $line_no = $n + 2;

            if ($row['mkt_code'] === '' || $row['model'] === '') {
                $this->error("Line {$line_no}: mkt_code and model are required.");

                return null;
            }
            if (isset($seen[$row['mkt_code']])) {
                $this->error("Line {$line_no}: {$row['mkt_code']} appears twice in the sheet.");

                return null;
            }
            if (! ctype_digit($row['price']) || (int) $row['price'] < (int) config('marketplace.auction.min_starting_price', 5)) {
                $this->error("Line {$line_no}: price must be a whole number of manat.");

                return null;
            }

            $seen[$row['mkt_code']] = true;
            $row['year'] = $row['year'] === '' ? null : (int) $row['year'];
            $row['price'] = (int) $row['price'];
            $row['unit'] = $row['unit'] === '' ? 'ədəd' : $row['unit'];
            $rows[] = $row;
        }

        return $rows;
    }
}
