<?php

namespace App\Console\Commands;

use App\Enums\ListingSource;
use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\PartnerStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Drop imported contact details, either on request or when they expire.
 *
 * The point of a temporary arrangement is that ending it is one command and
 * not an archaeology project. Without `--listings` the ads stay and only the
 * numbers go, which is what a seller asking to be un-listed usually wants.
 *
 * Runs nightly with `--expired` so anything past `contact_expires_at` clears
 * itself.
 */
class PurgeTapAzContacts extends Command
{
    protected $signature = 'tapaz:purge
        {--expired : Only sellers whose contact_expires_at has passed}
        {--phone=* : Only these numbers (E.164 or as written)}
        {--listings : Also hide the listings, not just the contacts}
        {--dry-run : Report what would go and change nothing}';

    protected $description = 'Remove imported tap.az contact details';

    public function handle(): int
    {
        $query = PartnerStore::query()->where('source', ListingSource::TapAz->value);

        if ($this->option('expired')) {
            $query->whereNotNull('contact_expires_at')
                ->where('contact_expires_at', '<=', now());
        }

        if ($phones = $this->option('phone')) {
            $query->where(function ($q) use ($phones) {
                foreach ($phones as $p) {
                    // The digits are what identify a number; how it was typed
                    // varies between rows.
                    $q->orWhere('phones', 'like', '%'.preg_replace('/\D+/', '', (string) $p).'%')
                        ->orWhere('phones', 'like', '%'.$p.'%');
                }
            });
        }

        $stores = $query->get();

        if ($stores->isEmpty()) {
            $this->line('Nothing to purge.');

            return self::SUCCESS;
        }

        $ids = $stores->pluck('external_id')->all();
        $listings = Listing::query()
            ->where('source', ListingSource::TapAz->value)
            ->whereIn('external_store_id', $ids)
            ->count();

        $this->line(sprintf(
            '%d sellers, %d listings%s%s',
            $stores->count(),
            $listings,
            $this->option('listings') ? ' (listings will be hidden)' : ' (listings kept)',
            $this->option('dry-run') ? '  (dry run)' : '',
        ));

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($stores, $ids) {
            // Overwrite rather than soft-delete: a number that is gone should be
            // gone from the row, not recoverable from it.
            PartnerStore::query()
                ->whereIn('id', $stores->pluck('id'))
                ->update([
                    'phones' => json_encode([]),
                    'email' => null,
                    'website' => null,
                    'address' => null,
                    'consent_basis' => 'withdrawn',
                    'contact_expires_at' => null,
                    'updated_at' => now(),
                ]);

            if ($this->option('listings')) {
                Listing::query()
                    ->where('source', ListingSource::TapAz->value)
                    ->whereIn('external_store_id', $ids)
                    ->update(['status' => ListingStatus::Inactive->value]);
            }
        });

        $this->info('Purged.');

        return self::SUCCESS;
    }
}
