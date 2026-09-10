<?php

namespace Database\Seeders;

use App\Enums\ApprovalStatus;
use App\Enums\AuctionStatus;
use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\SaleMode;
use App\Models\Auction;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Services\Auction\AuctionEngine;
use Illuminate\Database\Seeder;

/**
 * Three demo lots on the Üzv accounts so every auction state has something to
 * look at: a tractor closing within the hour with two bidders, a produce lot
 * with a hidden reserve and no bids yet, and a lot that sold yesterday whose
 * winner still has to pay. Bids go through the engine so the counters and
 * aliases are exactly what a real run produces.
 *
 * Safe to run on its own against a database that already has the demo users
 * (`php artisan db:seed --class=AuctionDemoSeeder`); it skips when they are
 * missing and never creates a second copy of a lot.
 */
class AuctionDemoSeeder extends Seeder
{
    public function run(): void
    {
        $uzv1 = User::query()->where('phone', '+994501000001')->first();
        $uzv2 = User::query()->where('phone', '+994501000002')->first();
        $uzv3 = User::query()->where('phone', '+994501000003')->first();
        if (! $uzv1 || ! $uzv2 || ! $uzv3) {
            $this->command?->warn('Demo members missing; skipping auction demo data.');

            return;
        }

        $categories = Category::all()->keyBy('slug');
        $machineryCat = $categories['machinery-for-sale'] ?? $categories['machinery-sale'] ?? $categories['tractor'];
        $produceCat = $categories['produce-nuts'] ?? $categories['produce'] ?? $categories['seed'];
        $seedCat = $categories['seed-wheat'] ?? $categories['seed'];
        $img = fn (string $file): string => rtrim((string) config('app.url'), '/').'/seed/'.$file;
        $engine = app(AuctionEngine::class);

        $lot = function (User $seller, Category $cat, array $attrs) use ($img): Listing {
            return Listing::query()->firstOrCreate(
                ['provider_id' => $seller->id, 'title' => $attrs['title']],
                $attrs + [
                    'category_id' => $cat->id,
                    'type' => ListingType::Goods->value,
                    'sale_mode' => SaleMode::Auction->value,
                    'status' => ListingStatus::Available->value,
                    'approval_status' => ApprovalStatus::Approved->value,
                    'approved_at' => now()->subDay(),
                    'currency' => 'AZN',
                    'price' => null,
                    'price_unit' => null,
                    'photo_url' => $img('tractor-2.jpg'),
                ],
            );
        };

        // 1. A used tractor, live, closing in 40 minutes, two bidders (Üzv 2 leads).
        $tractor = $lot($uzv1, $machineryCat, [
            'title' => 'MTZ Belarus 80, 2012',
            'description' => 'İşlək vəziyyətdə, 4 800 motosaat. Yeni təkərlər, sənədlər qaydasında. Gəncədən götürülür.',
            'quantity_available' => 1,
            'unit' => 'ədəd',
            'photo_url' => $img('tractor-2.jpg'),
            'photos' => [$img('tractor-2.jpg'), $img('tractor-1.jpg')],
            'attributes' => ['make' => 'MTZ Belarus', 'model' => '80', 'year' => 2012, 'horsepower' => 81, 'hours' => 4800],
        ]);
        if (! $tractor->auctions()->exists()) {
            $auction = Auction::create([
                'listing_id' => $tractor->id,
                'seller_id' => $uzv1->id,
                'status' => AuctionStatus::Live->value,
                'starting_price' => 2500,
                'duration_days' => 5,
                'starts_at' => now()->subDays(5)->addMinutes(40),
                'ends_at' => now()->addMinutes(40),
                'original_ends_at' => now()->addMinutes(40),
            ]);
            $engine->placeBid($auction, $uzv2, 3200, notify: false);
            $engine->placeBid($auction, $uzv3, 3000, notify: false); // → 3 050, Üzv 2 still leads
            $auction->watchers()->syncWithoutDetaching([$uzv3->id => ['created_at' => now()]]);
        }

        // 2. A produce lot with a hidden reserve and no bids yet, three days to go.
        $nuts = $lot($uzv3, $produceCat, [
            'title' => 'Fındıq, 2 ton',
            'description' => '2026 məhsulu, qurudulmuş, kisələrdə. Zaqataladan götürülür.',
            'quantity_available' => 2,
            'unit' => 'ton',
            'photo_url' => $img('produce-1.jpg'),
            'photos' => [$img('produce-1.jpg')],
            'attributes' => ['harvest' => 2026, 'grade' => 'A'],
        ]);
        if (! $nuts->auctions()->exists()) {
            Auction::create([
                'listing_id' => $nuts->id,
                'seller_id' => $uzv3->id,
                'status' => AuctionStatus::Live->value,
                'starting_price' => 3000,
                'reserve_price' => 4000,
                'duration_days' => 7,
                'starts_at' => now()->subDays(4),
                'ends_at' => now()->addDays(3),
                'original_ends_at' => now()->addDays(3),
            ]);
        }

        // 3. Wheat seed sold yesterday to Üzv 2; the order is still unpaid.
        $wheat = $lot($uzv1, $seedCat, [
            'title' => 'Buğda toxumu, 500 kq',
            'description' => 'Sertifikatlı qırmızı buğda toxumu, bir partiya.',
            'quantity_available' => 500,
            'unit' => 'kq',
            'photo_url' => $img('field-1.jpg'),
            'photos' => [$img('field-1.jpg')],
            'attributes' => ['variety' => 'Qırmızı buğda', 'grade' => 'A'],
        ]);
        if (! $wheat->auctions()->exists()) {
            $auction = Auction::create([
                'listing_id' => $wheat->id,
                'seller_id' => $uzv1->id,
                'status' => AuctionStatus::Live->value,
                'starting_price' => 900,
                'duration_days' => 3,
                'starts_at' => now()->subDays(4),
                'ends_at' => now()->subDay(),
                'original_ends_at' => now()->subDay(),
            ]);
            // Bid while it was still open, then let the engine close it.
            $auction->forceFill(['ends_at' => now()->addMinute()])->save();
            $engine->placeBid($auction, $uzv3, 1000, notify: false);
            $engine->placeBid($auction, $uzv2, 1250, notify: false); // → 1 050, Üzv 2 leads
            $auction->forceFill(['ends_at' => now()->subDay()])->save();
            $engine->close($auction->id);
            $auction->refresh()->forceFill(['closed_at' => now()->subDay(), 'payment_due_at' => now()->addDays(2)])->save();
        }
    }
}
