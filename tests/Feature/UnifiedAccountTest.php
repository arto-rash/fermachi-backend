<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Farm;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A single account can both sell (publish listings) and buy (place
 * bookings/orders) — and may never transact against its own listing.
 */
class UnifiedAccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
    }

    public function test_a_user_cannot_book_their_own_listing(): void
    {
        $member = User::factory()->create();
        $member->assignRole(UserRole::Member->value);

        $listing = Listing::factory()->create(['provider_id' => $member->id]);
        $farm = Farm::factory()->create(['user_id' => $member->id]);

        Sanctum::actingAs($member);

        $this->postJson('/api/bookings', [
            'listing_id' => $listing->id,
            'farm_id' => $farm->id,
            'scheduled_for' => now()->addDay()->toIso8601String(),
            'estimated_hours' => 3,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['listing_id']);
    }

    public function test_an_admin_cannot_place_a_booking(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Admin->value);

        $provider = User::factory()->create();
        $provider->assignRole(UserRole::Member->value);
        $listing = Listing::factory()->create(['provider_id' => $provider->id]);
        $farm = Farm::factory()->create(['user_id' => $admin->id]);

        Sanctum::actingAs($admin);

        $this->postJson('/api/bookings', [
            'listing_id' => $listing->id,
            'farm_id' => $farm->id,
            'scheduled_for' => now()->addDay()->toIso8601String(),
            'estimated_hours' => 3,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['listing_id']);
    }

    public function test_one_account_can_both_sell_and_buy(): void
    {
        // Two ordinary members, each providing a listing.
        $alice = User::factory()->create();
        $alice->assignRole(UserRole::Member->value);
        $aliceListing = Listing::factory()->create(['provider_id' => $alice->id]);
        $aliceFarm = Farm::factory()->create(['user_id' => $alice->id]);

        $bob = User::factory()->create();
        $bob->assignRole(UserRole::Member->value);
        $bobListing = Listing::factory()->create([
            'provider_id' => $bob->id,
            'price' => 60,
            'price_unit' => 'per_hour',
        ]);

        // Alice — who is herself a provider — books Bob's listing as a customer.
        Sanctum::actingAs($alice);

        $create = $this->postJson('/api/bookings', [
            'listing_id' => $bobListing->id,
            'farm_id' => $aliceFarm->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'estimated_hours' => 4,
        ])->assertCreated();

        // She is the customer on this booking…
        $this->assertEquals($alice->id, $create->json('data.customer.id'));
        $this->assertEquals($bob->id, $create->json('data.provider.id'));

        // …and still owns her own listing — no second account, no role switch.
        $this->assertEquals(1, $alice->listings()->count());
        $this->assertEquals(1, $alice->ordersAsCustomer()->count());
        $this->assertEquals($aliceListing->id, $alice->listings()->first()->id);
    }
}
