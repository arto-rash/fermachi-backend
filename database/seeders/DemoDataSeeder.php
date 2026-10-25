<?php

namespace Database\Seeders;

use App\Enums\BookingStatus;
use App\Enums\ListingType;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Farm;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\Review;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $categories = Category::all()->keyBy('slug');
        $tractorCat = $categories['tractor'];
        // Leaf nodes when the taxonomy migration has run, roots otherwise, so
        // the demo listings show a real "Toxum › Dənli › Buğda toxumu" path.
        $seedCat = $categories['seed-wheat'] ?? $categories['seed'];
        $fertilizerCat = $categories['fertilizer-urea'] ?? $categories['fertilizer'];
        $agronomyCat = $categories['agronomy'];

        // Self-hosted demo image URL (served from public/seed via APP_URL).
        $img = fn (string $file): string => rtrim((string) config('app.url'), '/').'/seed/'.$file;

        // --- Platform staff -------------------------------------------------
        // Demo numbers are the sign-in identity now (password is still
        // "password"), so they are fixed and memorable rather than faked. The
        // quick-login chips in web + mobile use exactly these.
        $admin = User::factory()->create([
            'name' => 'Admin',
            'email' => 'admin@fermachi.test',
            'phone' => '+994501000000',
            'password' => Hash::make('password'),
            'country' => 'AZ',
            'region' => 'Bakı',
        ]);
        $admin->assignRole(UserRole::Admin->value);

        // --- Member 1 ("uzv1@") – leans seller: owns a tractor + sells seed.
        $owner = User::factory()->create([
            'name' => 'Üzv 1',
            'email' => 'uzv1@fermachi.test',
            'phone' => '+994501000001',
            'password' => Hash::make('password'),
            'country' => 'AZ',
            'region' => 'Gəncə',
            'home_lat' => 40.6828,
            'home_lng' => 46.3606,
        ]);
        $owner->assignRole(UserRole::Member->value);

        // The flagship tractor rental – MTZ Belarus is the workhorse here.
        $demoTractor = Listing::factory()->create([
            'provider_id' => $owner->id,
            'category_id' => $tractorCat->id,
            'type' => ListingType::Rental->value,
            'title' => 'Mavi Nəhəng – MTZ Belarus 1221.3',
            'price' => 80,
            'price_unit' => 'per_hour',
            'currency' => 'AZN',
            'current_lat' => 40.6828,
            'current_lng' => 46.3606,
            'service_radius_km' => 100,
            'photo_url' => $img('tractor-1.jpg'),
            'attributes' => [
                'make' => 'MTZ Belarus',
                'model' => '1221.3',
                'year' => 2019,
                'horsepower' => 130,
                'registration_number' => '90-AB-123',
            ],
            'description' => 'Gəncə bölgəsində fəaliyyət göstərən, tam komplektli traktor.',
        ]);

        // The owner also sells wheat seed (goods).
        $ownerSeed = Listing::factory()->goods()->create([
            'provider_id' => $owner->id,
            'category_id' => $seedCat->id,
            'title' => 'Buğda toxumu (Qırmızı)',
            'price' => 2.5,
            'price_unit' => 'per_kg',
            'unit' => 'kq',
            'quantity_available' => 5000,
            'currency' => 'AZN',
            'photo_url' => $img('field-1.jpg'),
            'attributes' => ['variety' => 'Qırmızı buğda', 'grade' => 'A'],
            'description' => 'Yüksək cücərmə qabiliyyətli sertifikatlı buğda toxumu.',
        ]);

        // --- Member 2 ("uzv2@") – leans buyer: has a farm, places orders.
        $farmer = User::factory()->create([
            'name' => 'Üzv 2',
            'email' => 'uzv2@fermachi.test',
            'phone' => '+994501000002',
            'password' => Hash::make('password'),
            'country' => 'AZ',
            'region' => 'Şəki',
            'home_lat' => 41.1975,
            'home_lng' => 47.1700,
        ]);
        $farmer->assignRole(UserRole::Member->value);

        $demoFarm = Farm::factory()->create([
            'user_id' => $farmer->id,
            'name' => 'Üzv 2 Təsərrüfatı',
            'region' => 'Şəki',
            'country' => 'AZ',
            'latitude' => 41.1975,
            'longitude' => 47.1700,
            'size_hectares' => 12.5,
            'primary_crop' => 'buğda',
            'soil_type' => 'gillicə',
            'notes' => 'Şəkinin Oxud kəndi yaxınlığında ailə təsərrüfatı.',
        ]);

        // --- Member 3 ("uzv3@") – sells AND buys, owns equipment.
        $demo = User::factory()->create([
            'name' => 'Üzv 3',
            'email' => 'uzv3@fermachi.test',
            'phone' => '+994501000003',
            'password' => Hash::make('password'),
            'country' => 'AZ',
            'region' => 'Şəki',
            'home_lat' => 41.2000,
            'home_lng' => 47.1500,
        ]);
        $demo->assignRole(UserRole::Member->value);

        $demoFarm2 = Farm::factory()->create([
            'user_id' => $demo->id,
            'name' => 'Üzv 3 Bağçılığı',
            'region' => 'Şəki',
            'country' => 'AZ',
            'latitude' => 41.2000,
            'longitude' => 47.1500,
            'size_hectares' => 6.0,
            'primary_crop' => 'fındıq',
        ]);

        // demo SELLS: an agronomy service + a fertilizer goods listing.
        Listing::factory()->service()->create([
            'provider_id' => $demo->id,
            'category_id' => $agronomyCat->id,
            'title' => 'Aqronom məsləhəti – bağçılıq',
            'price' => 40,
            'price_unit' => 'per_hour',
            'currency' => 'AZN',
            'current_lat' => 41.2000,
            'current_lng' => 47.1500,
            'service_radius_km' => 60,
            'photo_url' => $img('service-2.jpg'),
            'attributes' => ['crew_size' => 1, 'skills' => ['agronomy', 'soil']],
            'description' => 'Sahə gəzintisi ilə aqrotexniki məsləhət.',
        ]);

        Listing::factory()->goods()->create([
            'provider_id' => $demo->id,
            'category_id' => $fertilizerCat->id,
            'title' => 'Azot gübrəsi (Karbamid)',
            'price' => 1.8,
            'price_unit' => 'per_kg',
            'unit' => 'kq',
            'quantity_available' => 3000,
            'currency' => 'AZN',
            'photo_url' => $img('produce-1.jpg'),
            'attributes' => ['variety' => 'Karbamid 46%', 'grade' => 'A'],
        ]);

        // demo BUYS: a completed goods order against the owner's wheat seed.
        $demoOrder = Booking::factory()->order()->create([
            'customer_id' => $demo->id,
            'provider_id' => $owner->id,
            'listing_id' => $ownerSeed->id,
            'category_id' => $ownerSeed->category_id,
            'status' => BookingStatus::Completed->value,
            'quantity' => 500,
            'unit_price' => $ownerSeed->price,
            'quoted_price' => 1250,
            'agreed_price' => 1250,
            'price_agreed_at' => now()->subDays(2),
            'final_price' => 1250,
            'currency' => 'AZN',
            'completed_at' => now()->subDay(),
            'notes' => 'Payız səpini üçün toxum.',
        ]);

        Payment::factory()->completed()->create([
            'booking_id' => $demoOrder->id,
            'payer_id' => $demo->id,
            'payee_id' => $owner->id,
            'amount' => $demoOrder->totalDue(), // the base (buyer pays no fee)
            'currency' => 'AZN',
            'method' => 'card',
        ]);

        // --- Spotlight rental bookings (farmer ↔ owner) ---------------------
        Booking::factory()->create([
            'customer_id' => $farmer->id,
            'provider_id' => $owner->id,
            'listing_id' => $demoTractor->id,
            'category_id' => $tractorCat->id,
            'farm_id' => $demoFarm->id,
            'status' => BookingStatus::Accepted->value,
            'estimated_hectares' => 8,
            'quoted_price' => 760,
            'agreed_price' => 760,
            'price_agreed_at' => now()->subHours(20),
            'currency' => 'AZN',
            'location_lat' => $demoFarm->latitude,
            'location_lng' => $demoFarm->longitude,
            'notes' => 'Səhər tezdən gəlin, hava isti olmasın.',
        ]);

        $completed = Booking::factory()->completed()->create([
            'customer_id' => $farmer->id,
            'provider_id' => $owner->id,
            'listing_id' => $demoTractor->id,
            'category_id' => $tractorCat->id,
            'farm_id' => $demoFarm->id,
            'estimated_hectares' => 5,
            'actual_hectares' => 5.2,
            'quoted_price' => 494,
            'agreed_price' => 494,
            'price_agreed_at' => now()->subDays(3),
            'final_price' => 494,
            'currency' => 'AZN',
            'location_lat' => $demoFarm->latitude,
            'location_lng' => $demoFarm->longitude,
        ]);

        Payment::factory()->completed()->create([
            'booking_id' => $completed->id,
            'payer_id' => $farmer->id,
            'payee_id' => $owner->id,
            'amount' => $completed->totalDue(), // the base (buyer pays no fee)
            'currency' => 'AZN',
            'method' => 'mobile_money',
        ]);

        Review::factory()->create([
            'booking_id' => $completed->id,
            'reviewer_id' => $farmer->id,
            'reviewee_id' => $owner->id,
            'listing_id' => $demoTractor->id,
            'rating' => 5,
            'direction' => 'customer_to_provider',
            'comment' => 'Çox peşəkar iş, vaxtından əvvəl bitirdilər. Təşəkkürlər!',
        ]);

        Booking::factory()->cancelled()->create([
            'customer_id' => $farmer->id,
            'provider_id' => $owner->id,
            'listing_id' => $demoTractor->id,
            'category_id' => $tractorCat->id,
            'farm_id' => $demoFarm->id,
        ]);

        // --- Registered machinery – gates who can take which jobs, and who
        //     hears about a nearby open request for that category. -----------
        $svc = fn (array $slugs): array => $categories->only($slugs)->pluck('id')->all();

        $ownerTractor = $owner->equipment()->create([
            'category_id' => $tractorCat->id,
            'name' => 'Mavi Nəhəng – MTZ Belarus 1221.3',
            'serial_number' => 'MTZ-1221-0007',
        ]);
        $ownerTractor->functions()->sync($svc(['plowing', 'harrowing', 'baling', 'transport']));

        $uzv3Tractor = $demo->equipment()->create([
            'category_id' => $tractorCat->id,
            'name' => 'John Deere 6155M',
            'serial_number' => 'JD-6155-2231',
        ]);
        $uzv3Tractor->functions()->sync($svc(['plowing', 'planting', 'harrowing']));

        $demoDrone = $demo->equipment()->create([
            'category_id' => $categories['drone']->id,
            'name' => 'DJI Agras T40',
            'serial_number' => 'DJI-T40-1188',
        ]);
        $demoDrone->functions()->sync($svc(['spraying']));
        // Demo machines are already checked by an admin (Tractor approval).
        foreach ([$ownerTractor, $uzv3Tractor, $demoDrone] as $e) {
            $e->forceFill(['approval_status' => 'approved', 'reviewed_at' => now()])->save();
        }

        // --- A wider population of dual-capability members ------------------
        $members = User::factory()->count(6)->create()->each(function (User $u) use ($tractorCat, $svc) {
            $u->assignRole(UserRole::Member->value);
            Farm::factory()->create(['user_id' => $u->id]);
            Listing::factory()->create([
                'provider_id' => $u->id,
                'category_id' => $tractorCat->id,
            ]);
            $tractor = $u->equipment()->create([
                'category_id' => $tractorCat->id,
                'name' => 'Traktor',
            ]);
            $tractor->forceFill(['approval_status' => 'approved', 'reviewed_at' => now()])->save();
            $tractor->functions()->sync($svc(['plowing', 'harrowing']));
        });

        // Random rental bookings – always against someone else's listing.
        $rentals = Listing::query()->where('type', ListingType::Rental->value)->get();

        $members->each(function (User $member) use ($rentals) {
            $farm = $member->farms->first();
            if (! $farm) {
                return;
            }

            $candidates = $rentals->where('provider_id', '!=', $member->id);
            if ($candidates->isEmpty()) {
                return;
            }

            for ($i = 0; $i < fake()->numberBetween(1, 3); $i++) {
                $listing = $candidates->random();
                Booking::factory()->create([
                    'customer_id' => $member->id,
                    'provider_id' => $listing->provider_id,
                    'listing_id' => $listing->id,
                    'category_id' => $listing->category_id,
                    'farm_id' => $farm->id,
                    'location_lat' => $farm->latitude,
                    'location_lng' => $farm->longitude,
                    'status' => fake()->randomElement([
                        BookingStatus::Pending->value,
                        BookingStatus::Accepted->value,
                        BookingStatus::InProgress->value,
                    ]),
                ]);
            }
        });

        // HƏRRAC (disabled): three auction lots in different states (see
        // AuctionDemoSeeder). Uncomment to bring them back.
        // $this->call(AuctionDemoSeeder::class);
        // The tractor side: owners, an operator, jobs in every stage.
        $this->call(TractorDemoSeeder::class);
    }
}
