<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\ListingStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Farm;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Guards on every booking state transition: expiry, start windows, consent-based
 * rescheduling, provider withdrawal, double-booking, overselling, and payment
 * amount integrity.
 */
class BookingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected User $customer;

    protected User $provider;

    protected Farm $farm;

    protected Listing $listing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->customer = User::factory()->create();
        $this->customer->assignRole(UserRole::Member->value);
        $this->provider = User::factory()->create();
        $this->provider->assignRole(UserRole::Member->value);

        $this->farm = Farm::factory()->create(['user_id' => $this->customer->id]);
        $this->listing = Listing::factory()->create([
            'provider_id' => $this->provider->id,
            'price' => 50,
            'price_unit' => 'per_hour',
            'currency' => 'AZN',
        ]);
    }

    protected function makeBooking(array $overrides = []): int
    {
        Sanctum::actingAs($this->customer);

        return $this->postJson('/api/bookings', array_merge([
            'listing_id' => $this->listing->id,
            'farm_id' => $this->farm->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'estimated_hours' => 6,
        ], $overrides))->assertCreated()->json('data.id');
    }

    // ---------------------------------------------------------------- expiry

    public function test_an_expired_pending_booking_cannot_be_accepted(): void
    {
        $id = $this->makeBooking();
        $this->travelTo(now()->addDays(3)); // scheduled time has passed

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/accept")->assertForbidden();
    }

    public function test_an_expired_open_request_cannot_be_claimed_and_is_hidden_from_the_feed(): void
    {
        Sanctum::actingAs($this->customer);
        $id = $this->postJson('/api/bookings', [
            'category_id' => $this->listing->category_id,
            'scheduled_for' => now()->addDay()->toIso8601String(),
            'location_lat' => 40.4,
            'location_lng' => 49.8,
        ])->json('data.id');

        $this->travelTo(now()->addDays(2));

        Sanctum::actingAs($this->provider);
        $this->getJson('/api/requests/open')
            ->assertOk()
            ->assertJsonMissing(['id' => $id]);
        $this->patchJson("/api/bookings/$id/claim")->assertForbidden();
    }

    public function test_expire_command_cancels_stale_pending_and_notifies_customer(): void
    {
        $id = $this->makeBooking();
        $this->travelTo(now()->addDays(3));

        $this->artisan('bookings:expire-pending')->assertSuccessful();

        $booking = Booking::find($id);
        $this->assertSame(BookingStatus::Cancelled, $booking->status);
        $this->assertSame('expired', $booking->cancellation_reason);
        $this->assertEquals(1, $this->customer->fresh()->notifications()
            ->where('data', 'like', '%booking_expired%')->count());
    }

    // ---------------------------------------------------------------- start window

    public function test_job_cannot_start_long_before_its_scheduled_time(): void
    {
        $id = $this->makeBooking();
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/accept")->assertOk(); // listed price → agreed

        // A job can't start until the buyer has funded escrow (300 base + 2% fee).
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$id/payments", ['amount' => 306, 'method' => 'cash'])->assertCreated();

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/start")->assertForbidden(); // 2 days early

        $this->travelTo(now()->addDays(2)->subHour()); // inside the 2h window
        $this->patchJson("/api/bookings/$id/start")->assertOk();
    }

    // ---------------------------------------------------------------- reschedule consent

    public function test_provider_cannot_silently_reschedule_on_accept(): void
    {
        $id = $this->makeBooking();
        $original = Booking::find($id)->scheduled_for;
        $newTime = now()->addDays(5)->startOfSecond();

        Sanctum::actingAs($this->provider);
        $res = $this->patchJson("/api/bookings/$id/accept", [
            'scheduled_for' => $newTime->toIso8601String(),
        ])->assertOk();

        // The time did NOT change; it became a proposal, and no auto price-agreement.
        $booking = Booking::find($id);
        $this->assertTrue($booking->scheduled_for->equalTo($original));
        $this->assertNotNull($booking->proposed_scheduled_for);
        $this->assertNull($res->json('data.agreed_price'));

        // Customer agrees → time applies and price locks.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$id/agree-price")->assertOk();

        $booking->refresh();
        $this->assertTrue($booking->scheduled_for->equalTo($newTime));
        $this->assertNull($booking->proposed_scheduled_for);
        $this->assertNotNull($booking->agreed_price);
    }

    public function test_customer_can_propose_a_new_time_after_acceptance(): void
    {
        $id = $this->makeBooking();
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/accept")->assertOk();

        $newTime = now()->addDays(4)->startOfSecond();
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$id/propose-price", [
            'scheduled_for' => $newTime->toIso8601String(),
        ])->assertOk();

        // Agreement voided until the provider consents.
        $this->assertNull(Booking::find($id)->agreed_price);

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/agree-price")->assertOk();
        $this->assertTrue(Booking::find($id)->scheduled_for->equalTo($newTime));
    }

    // ---------------------------------------------------------------- withdraw

    public function test_provider_withdrawal_reopens_an_open_request(): void
    {
        Sanctum::actingAs($this->customer);
        $id = $this->postJson('/api/bookings', [
            'category_id' => $this->listing->category_id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'location_lat' => 40.4,
            'location_lng' => 49.8,
        ])->json('data.id');

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/claim", ['quoted_price' => 300])->assertOk();
        $this->patchJson("/api/bookings/$id/withdraw", ['reason' => 'Machine broke down.'])
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Pending->value)
            ->assertJsonPath('data.is_open', true)
            ->assertJsonPath('data.quoted_price', null);

        // Another provider can claim it again; the customer was notified.
        $this->assertEquals(1, $this->customer->fresh()->notifications()
            ->where('data', 'like', '%booking_withdrawn%')->count());
    }

    public function test_provider_withdrawal_declines_a_direct_booking_and_frees_the_listing(): void
    {
        $id = $this->makeBooking();
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/accept")->assertOk();
        $this->assertSame(ListingStatus::Busy, $this->listing->fresh()->status);

        $this->patchJson("/api/bookings/$id/withdraw")->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Declined->value);
        $this->assertSame(ListingStatus::Available, $this->listing->fresh()->status);
    }

    public function test_provider_cannot_withdraw_after_starting(): void
    {
        $id = $this->makeBooking();
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/accept")->assertOk();

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$id/payments", ['amount' => 306, 'method' => 'cash'])->assertCreated();

        Sanctum::actingAs($this->provider);
        $this->travelTo(now()->addDays(2)->subHour());
        $this->patchJson("/api/bookings/$id/start")->assertOk();

        $this->patchJson("/api/bookings/$id/withdraw")->assertForbidden();
    }

    // ---------------------------------------------------------------- double-booking

    public function test_a_busy_listing_cannot_be_accepted_into_a_second_job(): void
    {
        $first = $this->makeBooking();
        $second = $this->makeBooking(['scheduled_for' => now()->addDays(3)->toIso8601String()]);

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$first/accept")->assertOk();
        $this->patchJson("/api/bookings/$second/accept")->assertStatus(422);
    }

    // ---------------------------------------------------------------- goods stock

    public function test_an_order_cannot_exceed_available_stock(): void
    {
        $goods = Listing::factory()->goods()->create([
            'provider_id' => $this->provider->id,
            'price' => 2,
            'price_unit' => 'per_kg',
            'unit' => 'kg',
            'quantity_available' => 100,
        ]);

        Sanctum::actingAs($this->customer);
        $this->postJson('/api/bookings', [
            'listing_id' => $goods->id,
            'quantity' => 500,
        ])->assertStatus(422)->assertJsonValidationErrors(['quantity']);
    }

    // ---------------------------------------------------------------- delivery (goods)

    protected function makeGoodsListing(array $overrides = []): Listing
    {
        return Listing::factory()->goods()->create(array_merge([
            'provider_id' => $this->provider->id,
            'price' => 2,
            'price_unit' => 'per_kg',
            'unit' => 'kg',
            'quantity_available' => 1000,
        ], $overrides));
    }

    public function test_pickup_orders_have_no_delivery_fee_and_pickup_is_the_default(): void
    {
        $goods = $this->makeGoodsListing();

        Sanctum::actingAs($this->customer);
        $res = $this->postJson('/api/bookings', [
            'listing_id' => $goods->id,
            'quantity' => 100,
        ])->assertCreated();

        $this->assertSame('pickup', $res->json('data.delivery_method'));
        $this->assertNull($res->json('data.delivery_fee'));
    }

    public function test_platform_delivery_is_rejected_as_coming_soon(): void
    {
        $goods = $this->makeGoodsListing();

        Sanctum::actingAs($this->customer);
        $this->postJson('/api/bookings', [
            'listing_id' => $goods->id,
            'quantity' => 100,
            'delivery_method' => 'platform',
        ])->assertStatus(422)->assertJsonValidationErrors(['delivery_method']);
    }

    public function test_seller_delivery_requires_a_destination(): void
    {
        $goods = $this->makeGoodsListing();

        Sanctum::actingAs($this->customer);
        $this->postJson('/api/bookings', [
            'listing_id' => $goods->id,
            'quantity' => 100,
            'delivery_method' => 'seller_delivery',
        ])->assertStatus(422)->assertJsonValidationErrors(['delivery_method']);
    }

    public function test_seller_delivery_fee_needs_consent_and_is_part_of_the_total(): void
    {
        $goods = $this->makeGoodsListing();

        // Order 100 kg @2 = 200, delivered by the seller to the farm.
        Sanctum::actingAs($this->customer);
        $id = $this->postJson('/api/bookings', [
            'listing_id' => $goods->id,
            'quantity' => 100,
            'delivery_method' => 'seller_delivery',
            'farm_id' => $this->farm->id,
        ])->assertCreated()->json('data.id');

        // Seller accepts and proposes a 30 AZN delivery fee → needs consent.
        Sanctum::actingAs($this->provider);
        $accept = $this->patchJson("/api/bookings/$id/accept", ['delivery_fee' => 30])->assertOk();
        $this->assertNull($accept->json('data.agreed_price'));
        $this->assertSame(30.0, (float) $accept->json('data.delivery_fee'));

        // Buyer agrees → goods price locks at 200; with delivery the base is 230
        // and the 2% buyer fee (4.60) brings total due to 234.60.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$id/agree-price")
            ->assertOk()
            ->assertJsonPath('data.agreed_price', 200)
            ->assertJsonPath('data.total_due', 234.6);

        // Buyer funds escrow — must pay exactly 234.60 (base 230 + 2% fee).
        $this->postJson("/api/bookings/$id/payments", ['amount' => 230, 'method' => 'cash'])
            ->assertStatus(422);
        $this->postJson("/api/bookings/$id/payments", ['amount' => 234.6, 'method' => 'cash'])
            ->assertCreated();
    }

    // ---------------------------------------------------------------- payment integrity

    public function test_payment_records_commission_split_for_buyer_and_seller(): void
    {
        $id = $this->makeBooking(); // agreed at 300
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/accept")->assertOk();

        Sanctum::actingAs($this->customer);
        // Both sides pay: the buyer adds a 2% fee (6) on top for a total of 306,
        // the provider nets 240 (300 − 20%); the platform's cut is the 66 between.
        $this->getJson("/api/bookings/$id")
            ->assertJsonPath('data.commission_rate', 0.2)
            ->assertJsonPath('data.buyer_commission_rate', 0.02) // 2% buyer fee
            ->assertJsonPath('data.buyer_fee', 6)          // 300 × 2%
            ->assertJsonPath('data.total_due', 306)        // agreed price + 2% fee
            ->assertJsonPath('data.provider_net', 240);    // 300 − 20%

        // The payment splits the charge into the platform's cut + the payout.
        $this->postJson("/api/bookings/$id/payments", ['amount' => 306, 'method' => 'cash'])
            ->assertCreated()
            ->assertJsonPath('data.amount', 306)
            ->assertJsonPath('data.commission_amount', 66) // 6 buyer fee + 60 seller
            ->assertJsonPath('data.payout_amount', 240);
    }

    public function test_payment_amount_must_match_the_total_due(): void
    {
        $id = $this->makeBooking();
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/accept")->assertOk(); // agreed at 300

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$id/payments", ['amount' => 1, 'method' => 'cash'])
            ->assertStatus(422);
        // Paying only the base (without the 2% buyer fee) is rejected.
        $this->postJson("/api/bookings/$id/payments", ['amount' => 300, 'method' => 'cash'])
            ->assertStatus(422);
        // Overpaying is rejected too.
        $this->postJson("/api/bookings/$id/payments", ['amount' => 315, 'method' => 'cash'])
            ->assertStatus(422);
        // The agreed price plus the 2% fee (306) is exactly what's due.
        $this->postJson("/api/bookings/$id/payments", ['amount' => 306, 'method' => 'cash'])
            ->assertCreated();
    }
}
