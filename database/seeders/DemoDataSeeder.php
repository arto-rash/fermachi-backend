<?php

namespace Database\Seeders;

use App\Enums\BookingStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Farm;
use App\Models\Implement;
use App\Models\Payment;
use App\Models\Review;
use App\Models\Service;
use App\Models\Tractor;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::factory()->create([
            'name' => 'Anar Adminov',
            'email' => 'admin@fermachi.test',
            'password' => Hash::make('password'),
            'country' => 'AZ',
            'region' => 'Bakı',
        ]);
        $admin->assignRole(UserRole::Admin->value);

        // 8 farmers, each with 1-2 farms
        $farmers = User::factory()->count(8)->create()->each(function (User $u) {
            $u->assignRole(UserRole::Farmer->value);
            Farm::factory()->count(fake()->numberBetween(1, 2))->create(['user_id' => $u->id]);
        });

        // Spotlight test users
        $demoFarmer = User::factory()->create([
            'name' => 'Elnur Məmmədov',
            'email' => 'farmer@fermachi.test',
            'password' => Hash::make('password'),
            'country' => 'AZ',
            'region' => 'Şəki',
            'home_lat' => 41.1975,
            'home_lng' => 47.1700,
        ]);
        $demoFarmer->assignRole(UserRole::Farmer->value);

        $demoFarm = Farm::factory()->create([
            'user_id' => $demoFarmer->id,
            'name' => 'Məmmədov Ailə Təsərrüfatı',
            'region' => 'Şəki',
            'country' => 'AZ',
            'latitude' => 41.1975,
            'longitude' => 47.1700,
            'size_hectares' => 12.5,
            'primary_crop' => 'buğda',
            'soil_type' => 'gillicə',
            'notes' => 'Şəkinin Oxud kəndi yaxınlığında ailə təsərrüfatı.',
        ]);

        // 4 owners with 1-3 tractors each
        $owners = User::factory()->count(4)->create()->each(function (User $u) {
            $u->assignRole(UserRole::Owner->value);
            Tractor::factory()->count(fake()->numberBetween(1, 3))->create(['owner_id' => $u->id]);
        });

        $demoOwner = User::factory()->create([
            'name' => 'Rəşad Əliyev',
            'email' => 'owner@fermachi.test',
            'password' => Hash::make('password'),
            'country' => 'AZ',
            'region' => 'Gəncə',
            'home_lat' => 40.6828,
            'home_lng' => 46.3606,
        ]);
        $demoOwner->assignRole(UserRole::Owner->value);

        // 4 operators
        $operators = User::factory()->count(4)->create()->each(
            fn (User $u) => $u->assignRole(UserRole::Operator->value)
        );

        $demoOperator = User::factory()->create([
            'name' => 'Tural Həsənov',
            'email' => 'operator@fermachi.test',
            'password' => Hash::make('password'),
            'country' => 'AZ',
            'region' => 'Gəncə',
            'home_lat' => 40.6828,
            'home_lng' => 46.3606,
        ]);
        $demoOperator->assignRole(UserRole::Operator->value);

        // Demo tractor — MTZ Belarus is the workhorse across Azerbaijani farms
        $demoTractor = Tractor::factory()->create([
            'owner_id' => $demoOwner->id,
            'operator_id' => $demoOperator->id,
            'name' => 'Mavi Nəhəng',
            'make' => 'MTZ Belarus',
            'model' => '1221.3',
            'horsepower' => 130,
            'hourly_rate' => 80,
            'daily_rate' => 550,
            'per_hectare_rate' => 95,
            'current_lat' => 40.6828,
            'current_lng' => 46.3606,
            'service_radius_km' => 100,
            'description' => 'Gəncə bölgəsində fəaliyyət göstərən, tam komplektli traktor.',
        ]);

        // Attach implements + services to all tractors
        $implements = Implement::all();
        $services = Service::all();

        Tractor::query()->get()->each(function (Tractor $t) use ($implements, $services) {
            $t->implements()->syncWithoutDetaching(
                $implements->random(min(3, $implements->count()))->pluck('id')->all()
            );
            $t->services()->syncWithoutDetaching(
                $services->random(min(4, $services->count()))->pluck('id')->all()
            );
        });

        // Sample bookings across statuses for the demo user
        $plowing = Service::where('slug', 'plowing')->first() ?? $services->first();

        Booking::factory()->create([
            'farmer_id' => $demoFarmer->id,
            'farm_id' => $demoFarm->id,
            'service_id' => $plowing->id,
            'tractor_id' => $demoTractor->id,
            'owner_id' => $demoOwner->id,
            'operator_id' => $demoOperator->id,
            'status' => BookingStatus::Accepted->value,
            'estimated_hectares' => 8,
            'quoted_price' => 760,
            'currency' => 'AZN',
            'notes' => 'Səhər tezdən gəlin, hava isti olmasın.',
        ]);

        $completed = Booking::factory()->completed()->create([
            'farmer_id' => $demoFarmer->id,
            'farm_id' => $demoFarm->id,
            'service_id' => $plowing->id,
            'tractor_id' => $demoTractor->id,
            'owner_id' => $demoOwner->id,
            'operator_id' => $demoOperator->id,
            'estimated_hectares' => 5,
            'actual_hectares' => 5.2,
            'quoted_price' => 475,
            'final_price' => 494,
            'currency' => 'AZN',
        ]);

        Payment::factory()->completed()->create([
            'booking_id' => $completed->id,
            'payer_id' => $demoFarmer->id,
            'payee_id' => $demoOwner->id,
            'amount' => $completed->final_price,
            'currency' => 'AZN',
            'method' => 'mobile_money',
        ]);

        Review::factory()->create([
            'booking_id' => $completed->id,
            'reviewer_id' => $demoFarmer->id,
            'reviewee_id' => $demoOwner->id,
            'tractor_id' => $demoTractor->id,
            'rating' => 5,
            'direction' => 'farmer_to_owner',
            'comment' => 'Çox peşəkar iş, vaxtından əvvəl bitirdilər. Təşəkkürlər!',
        ]);

        Booking::factory()->cancelled()->create([
            'farmer_id' => $demoFarmer->id,
            'farm_id' => $demoFarm->id,
            'service_id' => $plowing->id,
        ]);

        // Random bookings across the rest of the demo population
        $tractors = Tractor::query()->with('owner', 'operator')->get();

        $farmers->each(function (User $farmer) use ($tractors, $services) {
            $farm = $farmer->farms->first();
            if (! $farm) {
                return;
            }
            for ($i = 0; $i < fake()->numberBetween(1, 3); $i++) {
                $tractor = $tractors->random();
                Booking::factory()->create([
                    'farmer_id' => $farmer->id,
                    'farm_id' => $farm->id,
                    'service_id' => $services->random()->id,
                    'tractor_id' => $tractor->id,
                    'owner_id' => $tractor->owner_id,
                    'operator_id' => $tractor->operator_id,
                    'status' => fake()->randomElement([
                        BookingStatus::Pending->value,
                        BookingStatus::Accepted->value,
                        BookingStatus::InProgress->value,
                    ]),
                ]);
            }
        });
    }
}
