<?php

namespace App\Console\Commands;

use App\Models\Listing;
use App\Support\ListingPhoto;
use Illuminate\Console\Command;

/**
 * Put photographs on an imported lot.
 *
 * Yard photos arrive in a batch long after the paperwork, identified by
 * whichever column the photographer had to hand, so the lot is found by its
 * code and the files are stored exactly where an upload through the app would
 * have put them.
 */
class AttachLotPhotos extends Command
{
    protected $signature = 'auctions:attach-photos
        {code : The lot\'s MKT code}
        {files* : Image files to upload, in the order they should show}
        {--append : Keep the photos already on the lot and add these after them}
        {--dry-run : Check the files and change nothing}';

    protected $description = 'Upload photographs and attach them to an imported lot';

    public function handle(): int
    {
        $code = $this->argument('code');
        $listing = Listing::query()->where('attributes->mkt_code', $code)->first();
        if ($listing === null) {
            $this->error("No lot with code {$code}.");

            return self::FAILURE;
        }

        $files = [];
        foreach ($this->argument('files') as $path) {
            if (! is_readable($path)) {
                $this->error("Cannot read {$path}");

                return self::FAILURE;
            }
            if (! ListingPhoto::isShowable($path)) {
                $this->error("{$path} is ".mime_content_type($path).', which the apps cannot show.');

                return self::FAILURE;
            }
            $files[] = $path;
        }

        if ($this->option('dry-run')) {
            $this->info(sprintf('%s: %d file(s) ready for "%s".', $code, count($files), $listing->title));

            return self::SUCCESS;
        }

        $urls = $this->option('append') ? array_values((array) $listing->photos) : [];

        foreach ($files as $path) {
            $urls[] = ListingPhoto::store($path);
            $this->line('  '.basename($path).' '.$this->size($path));
        }

        // photo_url is the legacy single image every older client reads, and
        // the card everywhere shows photos[0]; they have to agree.
        $listing->update(['photos' => $urls, 'photo_url' => $urls[0] ?? null]);

        $this->info("{$code}: ".count($urls).' photo(s) on "'.$listing->title.'".');

        return self::SUCCESS;
    }

    /** Human-sized file size, for the one line that shows what shrinking saved. */
    private function size(string $path): string
    {
        return round(filesize($path) / 1024).'KB';
    }
}
