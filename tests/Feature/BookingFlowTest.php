<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Farm;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookingFlowTest extends TestCase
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

        // Unified accounts: customer and provider are plain members.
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

    public function test_full_happy_path_pending_to_completed_to_paid_to_reviewed(): void
    {
        // 1. Customer creates a booking against a specific listing.
        Sanctum::actingAs($this->customer);

        $create = $this->postJson('/api/bookings', [
            'listing_id' => $this->listing->id,
            'farm_id' => $this->farm->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'estimated_hectares' => 5,
            'estimated_hours' => 6,
            'notes' => 'Please bring a heavy plow.',
        ])->assertCreated();

        $bookingId = $create->json('data.id');
        $this->assertEquals(BookingStatus::Pending->value, $create->json('data.status'));
        // provider is resolved from the chosen listing
        $this->assertEquals($this->provider->id, $create->json('data.provider.id'));

        // 2. Provider accepts with a different price — that's a proposal, not a deal.
        Sanctum::actingAs($this->provider);

        $accept = $this->patchJson("/api/bookings/$bookingId/accept", [
            'quoted_price' => 350,
        ])->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value);
        $this->assertNull($accept->json('data.agreed_price'));

        // The job cannot start until the customer agrees to the price.
        $this->patchJson("/api/bookings/$bookingId/start")->assertForbidden();

        // 3. Customer agrees to the proposed price — the deal is locked.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$bookingId/agree-price")
            ->assertOk()
            ->assertJsonPath('data.agreed_price', 350);

        // 4. Customer funds escrow upfront (357: 350 base + 2% buyer fee) — HELD,
        //    not released. A job can't even start until it's funded.
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$bookingId/start")->assertForbidden(); // not funded yet

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$bookingId/payments", [
            'amount' => 357,
            'method' => 'mobile_money',
        ])->assertCreated()
            ->assertJsonPath('data.status', PaymentStatus::Held->value);

        // 5. Provider starts the job — but only near the scheduled time.
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$bookingId/start")->assertForbidden(); // 2 days early

        $this->travelTo(now()->addDays(2)->subHour());
        $this->patchJson("/api/bookings/$bookingId/start")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::InProgress->value);

        // 6. Provider marks the job done — it stays IN PROGRESS until the
        //    customer also confirms (the money is still held in escrow).
        $this->patchJson("/api/bookings/$bookingId/complete", [
            'actual_hectares' => 5.2,
            'actual_hours' => 6,
            'completion_notes' => 'Finished without issue.',
        ])->assertOk()
            ->assertJsonPath('data.status', BookingStatus::InProgress->value);

        // 7. Customer confirms done → completed at the agreed price, and the
        //    escrowed payout auto-releases to the provider.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$bookingId/confirm-done")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Completed->value)
            ->assertJsonPath('data.final_price', 350)
            ->assertJsonPath('data.is_paid', true);

        $this->assertDatabaseHas('payments', [
            'booking_id' => $bookingId,
            'payee_id' => $this->provider->id,
            'status' => PaymentStatus::Completed->value,
        ]);

        // 8. Customer leaves a review.
        $this->postJson("/api/bookings/$bookingId/review", [
            'rating' => 5,
            'comment' => 'Excellent service!',
        ])->assertCreated()
            ->assertJsonPath('data.rating', 5);

        // Provider and listing ratings are recalculated.
        $this->provider->refresh();
        $this->listing->refresh();
        $this->assertEquals(1, (int) $this->provider->rating_count);
        $this->assertSame(5.0, (float) $this->provider->rating_avg);
        $this->assertEquals(1, (int) $this->listing->rating_count);
    }

    public function test_customer_can_cancel_their_own_pending_booking(): void
    {
        Sanctum::actingAs($this->customer);

        $booking = $this->createBooking();

        $this->patchJson("/api/bookings/$booking/cancel", [
            'reason' => 'Plans changed.',
        ])->assertOk()->assertJsonPath('data.status', BookingStatus::Cancelled->value);
    }

    public function test_customer_can_counter_offer_and_provider_agrees(): void
    {
        Sanctum::actingAs($this->customer);
        $booking = $this->createBooking();

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$booking/accept", ['quoted_price' => 400])->assertOk();

        // Customer counters; provider can't agree with their own proposal.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$booking/propose-price", ['price' => 320])
            ->assertOk()
            ->assertJsonPath('data.quoted_price', 320)
            ->assertJsonPath('data.agreed_price', null);

        $this->patchJson("/api/bookings/$booking/agree-price")->assertForbidden();

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$booking/agree-price")
            ->assertOk()
            ->assertJsonPath('data.agreed_price', 320);
    }

    public function test_accepting_without_changing_the_quote_locks_the_listed_price(): void
    {
        Sanctum::actingAs($this->customer);
        $booking = $this->createBooking(); // per_hour 50 × 6h = 300 estimate

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$booking/accept")
            ->assertOk()
            ->assertJsonPath('data.agreed_price', 300);
    }

    public function test_late_cancellation_of_an_accepted_booking_incurs_a_fee(): void
    {
        Sanctum::actingAs($this->customer);
        $booking = $this->postJson('/api/bookings', [
            'listing_id' => $this->listing->id,
            'farm_id' => $this->farm->id,
            'scheduled_for' => now()->addHours(4)->toIso8601String(),
            'estimated_hours' => 6,
        ])->json('data.id');

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$booking/accept")->assertOk(); // agreed at 300

        // Less than 6 hours to the start — allowed, but a 15% fee applies.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$booking/cancel", ['reason' => 'Too expensive.'])
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Cancelled->value)
            ->assertJsonPath('data.cancellation_fee', 45)   // 15% of 300
            ->assertJsonPath('data.total_due', 45);

        // The fee is payable — and only at the exact amount.
        $this->postJson("/api/bookings/$booking/payments", ['amount' => 10, 'method' => 'cash'])
            ->assertStatus(422);
        $this->postJson("/api/bookings/$booking/payments", ['amount' => 45, 'method' => 'cash'])
            ->assertCreated();
    }

    public function test_late_cancellation_without_an_agreed_price_is_free(): void
    {
        Sanctum::actingAs($this->customer);
        $booking = $this->postJson('/api/bookings', [
            'listing_id' => $this->listing->id,
            'farm_id' => $this->farm->id,
            'scheduled_for' => now()->addHours(4)->toIso8601String(),
            'estimated_hours' => 6,
        ])->json('data.id');

        // Provider accepts but quotes a DIFFERENT price — no agreement yet.
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$booking/accept", ['quoted_price' => 999])->assertOk();

        // No agreement = no monetary commitment = no fee, even inside the window.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$booking/cancel")
            ->assertOk()
            ->assertJsonPath('data.cancellation_fee', null);
    }

    public function test_customer_can_cancel_accepted_booking_more_than_6_hours_before_start(): void
    {
        Sanctum::actingAs($this->customer);
        $booking = $this->createBooking(); // scheduled in 2 days

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$booking/accept", ['quoted_price' => 9999])->assertOk();

        // No agreement on price — customer walks away in time.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$booking/cancel", ['reason' => 'Could not agree on price.'])
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Cancelled->value);
    }

    public function test_estimated_hectares_default_to_the_farm_size(): void
    {
        $this->farm->update(['size_hectares' => 12.5]);

        Sanctum::actingAs($this->customer);
        $res = $this->postJson('/api/bookings', [
            'listing_id' => $this->listing->id,
            'farm_id' => $this->farm->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'estimated_hours' => 6,
        ])->assertCreated();

        $this->assertSame(12.5, (float) $res->json('data.estimated_hectares'));
    }

    public function test_provider_can_decline_a_pending_booking(): void
    {
        Sanctum::actingAs($this->customer);
        $booking = $this->createBooking();

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$booking/decline", ['reason' => 'No availability.'])
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Declined->value);
    }

    public function test_a_stranger_cannot_see_a_booking(): void
    {
        Sanctum::actingAs($this->customer);
        $booking = $this->createBooking();

        $stranger = User::factory()->create();
        $stranger->assignRole(UserRole::Member->value);

        Sanctum::actingAs($stranger);
        $this->getJson("/api/bookings/$booking")->assertForbidden();
    }

    public function test_review_is_blocked_until_booking_is_completed(): void
    {
        Sanctum::actingAs($this->customer);
        $booking = $this->createBooking();

        $this->postJson("/api/bookings/$booking/review", [
            'rating' => 5,
        ])->assertForbidden();
    }

    protected function createBooking(): int
    {
        return $this->postJson('/api/bookings', [
            'listing_id' => $this->listing->id,
            'farm_id' => $this->farm->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'estimated_hectares' => 5,
            'estimated_hours' => 6,
        ])->json('data.id');
    }
}
