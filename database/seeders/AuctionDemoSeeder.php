<?php

namespace Database\Seeders;

use App\Enums\ApprovalStatus;
use App\Enums\AuctionEventStatus;
use App\Enums\AuctionStatus;
use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\LotGrade;
use App\Enums\SaleMode;
use App\Models\Auction;
use App\Models\AuctionEvent;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Services\Auction\AuctionEngine;
use Illuminate\Database\Seeder;

/**
 * Demo auction data: one dated sale two months out with a catalogue of lots
 * (a tractor, a trailer, a combine for parts and a scrap lot), plus three
 * standalone lots covering the states that are worth looking at, so every
 * screen has something real behind it.
 *
 * Bids go through AuctionEngine so counters, aliases and history are exactly
 * what a real run produces. Safe to re-run: it skips what already exists.
 *
 *   php artisan db:seed --class=AuctionDemoSeeder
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

        // Every demo bidder has proven their identity, or none of them could bid.
        User::query()->whereIn('id', [$uzv1->id, $uzv2->id, $uzv3->id])
            ->whereNull('sima_verified_at')
            ->update(['sima_verified_at' => now(), 'sima_ref' => 'sima_demo']);

        $categories = Category::all()->keyBy('slug');
        $machinery = $categories['machinery-for-sale'] ?? $categories['machinery-sale'] ?? $categories['tractor'];
        $trailers = $categories['trailers'] ?? $machinery;
        $parts = $categories['spare-parts'] ?? $machinery;
        $produce = $categories['produce-nuts'] ?? $categories['produce'] ?? $categories['seed'];
        $seed = $categories['seed-wheat'] ?? $categories['seed'];
        $img = fn (string $file): string => rtrim((string) config('app.url'), '/').'/seed/'.$file;
        $engine = app(AuctionEngine::class);

        $lot = function (User $seller, Category $cat, LotGrade $grade, array $attrs) use ($img): Listing {
            return Listing::query()->firstOrCreate(
                ['provider_id' => $seller->id, 'title' => $attrs['title']],
                $attrs + [
                    'category_id' => $cat->id,
                    'type' => ListingType::Goods->value,
                    'sale_mode' => SaleMode::Auction->value,
                    'lot_grade' => $grade->value,
                    'status' => ListingStatus::Available->value,
                    'approval_status' => ApprovalStatus::Approved->value,
                    'approved_at' => now()->subDay(),
                    'currency' => 'AZN',
                    'price' => null,
                    'price_unit' => null,
                    'quantity_available' => 1,
                    'unit' => 'ədəd',
                    'photo_url' => $img('tractor-2.jpg'),
                ],
            );
        };

        // ---- The flagship sale, two months out -----------------------------
        $lead = (int) config('marketplace.auction.event_lead_days', 60);
        $sale = AuctionEvent::query()->firstOrCreate(
            ['slug' => 'gence-texnika-herraci'],
            [
                'title' => 'Gəncə texnika hərracı',
                'description' => 'İşlənmiş kənd təsərrüfatı texnikası, qoşqular və ehtiyat hissələri. '
                    .'Hər lot müstəqil baxışdan keçib, vəziyyət hesabatı elanda göstərilib.',
                'location' => 'Gəncə, Nizami rayonu',
                'lat' => 40.6828,
                'lng' => 46.3606,
                'status' => AuctionEventStatus::Draft->value,
                'starts_at' => now()->addDays($lead)->setTime(11, 0),
                'ends_at' => now()->addDays($lead)->setTime(12, 0),
                'lot_interval_seconds' => 120,
                'inspection_note' => 'Baxış günləri: hərracdan 2 gün əvvəl, 10:00-17:00.',
                'photo_url' => $img('field-1.jpg'),
            ],
        );

        if (! $sale->auctions()->exists()) {
            // 1. A working tractor: the headline lot, with a take-it-now price.
            $this->fileLot($sale, $lot($uzv1, $machinery, LotGrade::Reparable, [
                'title' => 'MTZ Belarus 1221.3, 2016',
                'description' => 'İşlək vəziyyətdə, tam komplekt. Sənədlər qaydasındadır.',
                'photos' => [$img('tractor-2.jpg'), $img('tractor-1.jpg')],
                'attributes' => [
                    'make' => 'MTZ Belarus',
                    'model' => '1221.3',
                    'year' => 2016,
                    'hours' => 6200,
                    'horsepower' => 130,
                    'serial_number' => 'MTZ1221-2016-8841',
                    'maintenance_history' => '2024: mühərrik təmiri (yeni porşen qrupu). 2025: hidravlik nasos dəyişilib. Hər 250 saatdan bir yağ dəyişimi.',
                    'condition' => [
                        'engine' => 'works', 'transmission' => 'works', 'hydraulics' => 'works',
                        'undercarriage' => 'repair', 'cab_electrics' => 'works', 'tyres' => 'repair',
                    ],
                ],
            ]), startingPrice: 14000, buyNow: 24000, reserve: 18000);

            // 2. A trailer: qoşqular are lots in their own right.
            $this->fileLot($sale, $lot($uzv1, $trailers, LotGrade::Reparable, [
                'title' => '2PTS-4 qoşqu, 4 ton',
                'description' => 'Kuzov bütöv, əyləc sistemi işlək. Rənglənməyə ehtiyacı var.',
                'photo_url' => $img('field-1.jpg'),
                'photos' => [$img('field-1.jpg')],
                'attributes' => [
                    'make' => '2PTS-4',
                    'year' => 2009,
                    'maintenance_history' => 'Ox podşipnikləri 2023-də dəyişilib.',
                    'condition' => ['undercarriage' => 'works', 'tyres' => 'repair'],
                ],
            ]), startingPrice: 2500, buyNow: 4200);

            // 3. A combine sold as a donor unit.
            $this->fileLot($sale, $lot($uzv3, $parts, LotGrade::Parts, [
                'title' => 'Niva SK-5 biçərdöyən, hissələr üçün',
                'description' => 'İşləmir. Mühərrik və transmissiya sökülmə üçün yararlıdır.',
                'photo_url' => $img('harvester-1.jpg'),
                'photos' => [$img('harvester-1.jpg')],
                'attributes' => [
                    'make' => 'Niva',
                    'model' => 'SK-5',
                    'year' => 1994,
                    'maintenance_history' => '2019-dan bəri işlədilmir, açıq havada saxlanılıb.',
                    'condition' => [
                        'engine' => 'repair', 'transmission' => 'unknown',
                        'hydraulics' => 'broken', 'cab_electrics' => 'broken',
                    ],
                ],
            ]), startingPrice: 1800);

            // 4. Scrap: sold by weight, to a different buyer entirely.
            $this->fileLot($sale, $lot($uzv3, $parts, LotGrade::Scrap, [
                'title' => 'Metal qırıntı, təxminən 3 ton',
                'description' => 'Köhnə texnika qalıqları. Yüklənmə alıcının hesabınadır.',
                'photo_url' => $img('field-1.jpg'),
                'photos' => [$img('field-1.jpg')],
                'quantity_available' => 3,
                'unit' => 'ton',
                'attributes' => ['maintenance_history' => null],
            ]), startingPrice: 900);

            // Publishing starts the countdown and opens every lot for bids.
            $engine->publishEvent($sale->refresh());

            // Advance bids on the headline lot, from the day it opened.
            $tractor = $sale->auctions()->orderBy('lot_number')->first();
            if ($tractor) {
                $engine->placeBid($tractor, $uzv2, 16000, notify: false);
                $engine->placeBid($tractor, $uzv3, 15500, notify: false);
            }
        }

        // ---- Standalone lots, for the states worth demonstrating -----------
        $nuts = $lot($uzv3, $produce, LotGrade::Reparable, [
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

        // Sold yesterday, still unpaid: the winner's payment screen has a job.
        $wheat = $lot($uzv1, $seed, LotGrade::Reparable, [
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
                'ends_at' => now()->addMinute(),
                'original_ends_at' => now()->addMinute(),
            ]);
            $engine->placeBid($auction, $uzv3, 1000, notify: false);
            $engine->placeBid($auction, $uzv2, 1250, notify: false);
            $auction->forceFill(['ends_at' => now()->subDay()])->save();
            $engine->close($auction->id);
            $auction->refresh()->forceFill(['closed_at' => now()->subDay(), 'payment_due_at' => now()->addDays(2)])->save();
        }
    }

    /** Put a lot into the sale, unnumbered until the sale is published. */
    private function fileLot(AuctionEvent $sale, Listing $listing, int $startingPrice, ?int $buyNow = null, ?int $reserve = null): void
    {
        if ($listing->auctions()->exists()) {
            return;
        }

        Auction::create([
            'listing_id' => $listing->id,
            'seller_id' => $listing->provider_id,
            'event_id' => $sale->id,
            'status' => AuctionStatus::Draft->value,
            'starting_price' => $startingPrice,
            'reserve_price' => $reserve,
            'buy_now_price' => $buyNow,
            'duration_days' => null,
        ]);
    }
}
