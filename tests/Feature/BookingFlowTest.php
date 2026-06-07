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

    protected User $operator;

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

        $this->operator = User::factory()->create();
        $this->operator->assignRole(UserRole::Member->value);
        $this->operator->assignRole(UserRole::Operator->value);

        $this->farm = Farm::factory()->create(['user_id' => $this->customer->id]);
        $this->listing = Listing::factory()->create([
            'provider_id' => $this->provider->id,
            'operator_id' => $this->operator->id,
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

        // 2. Provider accepts — no tractor assignment needed any more.
        Sanctum::actingAs($this->provider);

        $this->patchJson("/api/bookings/$bookingId/accept", [
            'quoted_price' => 350,
        ])->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value);

        // 3. Provider starts the job.
        $this->patchJson("/api/bookings/$bookingId/start")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::InProgress->value);

        // 4. Provider completes with a final price.
        $this->patchJson("/api/bookings/$bookingId/complete", [
            'final_price' => 360,
            'actual_hectares' => 5.2,
            'actual_hours' => 6,
            'completion_notes' => 'Finished without issue.',
        ])->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Completed->value);

        // 5. Customer pays.
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$bookingId/payments", [
            'amount' => 360,
            'method' => 'mobile_money',
        ])->assertCreated()
            ->assertJsonPath('data.status', PaymentStatus::Completed->value);

        $this->assertDatabaseHas('payments', [
            'booking_id' => $bookingId,
            'payee_id' => $this->provider->id,
            'status' => PaymentStatus::Completed->value,
        ]);

        // 6. Customer leaves a review.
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
