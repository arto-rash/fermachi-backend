<?php

namespace App\Console\Commands;

use App\Actions\Listings\CreateListing;
use App\Enums\ListingType;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Support\HouseSeller;
use App\Support\ListingPhoto;
use Illuminate\Console\Command;

/**
 * Post yard stock: machines Fermachi has in quantity, photographed as a group
 * rather than one by one, sold by agreement rather than at a listed price.
 *
 * Not auction lots. A lot is one identified machine opening at a figure; this
 * is "we have these, come and talk", which the product already renders as
 * "Qiymət razılaşma ilə" whenever a listing carries no price.
 *
 * The manifest is a JSON array of {title, category_id, description, photos[],
 * quantity?, unit?}; re-running skips a title that is already listed, so a
 * manifest can be extended as more of the yard is photographed.
 */
class AddStockListings extends Command
{
    protected $signature = 'listings:add-stock
        {manifest : JSON file describing the listings to post}
        {--seller= : Provider user id; omit to list under the house account}
        {--dry-run : Show what would be posted and write nothing}';

    protected $description = 'Post price-on-request stock listings with their photos';

    public function handle(CreateListing $create): int
    {
        $entries = $this->read($this->argument('manifest'));
        if ($entries === null) {
            return self::FAILURE;
        }

        $admin = User::role(UserRole::Admin->value)->orderBy('id')->first();
        $seller = $this->option('seller')
            ? User::find((int) $this->option('seller'))
            : HouseSeller::user();

        if ($admin === null || $seller === null) {
            $this->error('Need an admin to post as and a seller to post for.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $made = $skipped = 0;

        foreach ($entries as $entry) {
            if (Listing::query()->where('provider_id', $seller->id)->where('title', $entry['title'])->exists()) {
                $this->line("  skip  {$entry['title']} (already listed)");
                $skipped++;

                continue;
            }

            if ($dry) {
                $this->line(sprintf('  would  %-34s cat %-3d %d photo(s)', $entry['title'], $entry['category_id'], count($entry['photos'])));
                $made++;

                continue;
            }

            $urls = array_map(fn (string $p) => ListingPhoto::store($p), $entry['photos']);

            $listing = $create(
                seller: $seller,
                data: [
                    'category_id' => $entry['category_id'],
                    'type' => ListingType::Goods->value,
                    'title' => $entry['title'],
                    'description' => $entry['description'],
                    // No price at all: that is what makes the card read
                    // "Qiymət razılaşma ilə" rather than showing a figure.
                    'price' => null,
                    'currency' => 'AZN',
                    'quantity_available' => $entry['quantity'],
                    'unit' => $entry['unit'],
                    'photos' => $urls,
                    'photo_url' => $urls[0] ?? null,
                ],
                approvedBy: $admin,
            );

            $this->line(sprintf('  made   #%-6d %-34s %d photo(s)', $listing->id, $listing->title, count($urls)));
            $made++;
        }

        $this->info(($dry ? 'Would post ' : 'Posted ')."{$made}, skipped {$skipped}.");

        return self::SUCCESS;
    }

    /**
     * @return list<array<string, mixed>>|null Null when the manifest is unusable.
     */
    private function read(string $path): ?array
    {
        if (! is_readable($path)) {
            $this->error("Cannot read {$path}");

            return null;
        }

        $raw = json_decode((string) file_get_contents($path), true);
        if (! is_array($raw)) {
            $this->error('The manifest must be a JSON array.');

            return null;
        }

        $entries = [];
        foreach ($raw as $i => $entry) {
            $where = 'Entry '.($i + 1);
            $title = trim((string) ($entry['title'] ?? ''));
            $categoryId = (int) ($entry['category_id'] ?? 0);

            if ($title === '') {
                $this->error("{$where}: a title is required.");

                return null;
            }

            $category = Category::find($categoryId);
            if ($category === null || $category->type !== ListingType::Goods) {
                $this->error("{$where}: category {$categoryId} is not a goods category.");

                return null;
            }

            $photos = array_values((array) ($entry['photos'] ?? []));
            foreach ($photos as $photo) {
                if (! is_readable($photo)) {
                    $this->error("{$where}: cannot read {$photo}");

                    return null;
                }
                if (! ListingPhoto::isShowable($photo)) {
                    $this->error("{$where}: {$photo} is not an image the apps can show.");

                    return null;
                }
            }
            if ($photos === []) {
                $this->error("{$where}: stock sold by agreement is only worth listing with a photo.");

                return null;
            }

            $entries[] = [
                'title' => $title,
                'category_id' => $categoryId,
                'description' => trim((string) ($entry['description'] ?? '')) ?: null,
                'photos' => $photos,
                'quantity' => isset($entry['quantity']) ? (float) $entry['quantity'] : null,
                'unit' => $entry['unit'] ?? null,
            ];
        }

        return $entries;
    }
}
