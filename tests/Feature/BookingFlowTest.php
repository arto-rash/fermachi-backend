<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Farm;
use App\Models\Service;
use App\Models\Tractor;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BookingFlowTest extends TestCase
{
    use RefreshDatabase;

    protected User $farmer;
    protected User $owner;
    protected Farm $farm;
    protected Service $service;
    protected Tractor $tractor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->farmer = User::factory()->create();
        $this->farmer->assignRole(UserRole::Farmer->value);

        $this->owner = User::factory()->create();
        $this->owner->assignRole(UserRole::Owner->value);

        $this->farm = Farm::factory()->create(['user_id' => $this->farmer->id]);
        $this->service = Service::first();
        $this->tractor = Tractor::factory()->create(['owner_id' => $this->owner->id]);
    }

    public function test_full_happy_path_pending_to_completed_to_paid_to_reviewed(): void
    {
        // 1. Farmer creates booking
        Sanctum::actingAs($this->farmer);

        $create = $this->postJson('/api/bookings', [
            'farm_id' => $this->farm->id,
            'service_id' => $this->service->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'estimated_hectares' => 5,
            'estimated_hours' => 6,
            'notes' => 'Please bring a heavy plow.',
        ])->assertCreated();

        $bookingId = $create->json('data.id');
        $this->assertEquals(BookingStatus::Pending->value, $create->json('data.status'));

        // 2. Owner accepts (assigning their tractor)
        Sanctum::actingAs($this->owner);

        $this->patchJson("/api/bookings/$bookingId/accept", [
            'tractor_id' => $this->tractor->id,
            'quoted_price' => 350,
        ])->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value);

        // 3. Owner starts the job
        $this->patchJson("/api/bookings/$bookingId/start")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::InProgress->value);

        // 4. Owner completes with final price
        $this->patchJson("/api/bookings/$bookingId/complete", [
            'final_price' => 360,
            'actual_hectares' => 5.2,
            'actual_hours' => 6,
            'completion_notes' => 'Finished without issue.',
        ])->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Completed->value);

        // 5. Farmer pays
        Sanctum::actingAs($this->farmer);
        $payResponse = $this->postJson("/api/bookings/$bookingId/payments", [
            'amount' => 360,
            'method' => 'mobile_money',
        ])->assertCreated()
            ->assertJsonPath('data.status', PaymentStatus::Completed->value);

        $this->assertDatabaseHas('payments', [
            'booking_id' => $bookingId,
            'status' => PaymentStatus::Completed->value,
        ]);

        // 6. Farmer leaves a review
        $this->postJson("/api/bookings/$bookingId/review", [
            'rating' => 5,
            'comment' => 'Excellent service!',
        ])->assertCreated()
            ->assertJsonPath('data.rating', 5);

        // Owner rating should be updated
        $this->owner->refresh();
        $this->assertEquals(1, (int) $this->owner->rating_count);
        $this->assertSame(5.0, (float) $this->owner->rating_avg);
    }

    public function test_farmer_can_cancel_their_own_pending_booking(): void
    {
        Sanctum::actingAs($this->farmer);

        $booking = $this->postJson('/api/bookings', [
            'farm_id' => $this->farm->id,
            'service_id' => $this->service->id,
            'scheduled_for' => now()->addDays(1)->toIso8601String(),
            'estimated_hectares' => 4,
        ])->json('data.id');

        $this->patchJson("/api/bookings/$booking/cancel", [
            'reason' => 'Plans changed.',
        ])->assertOk()->assertJsonPath('data.status', BookingStatus::Cancelled->value);
    }

    public function test_owner_can_decline_a_pending_booking(): void
    {
        Sanctum::actingAs($this->farmer);
        $booking = $this->postJson('/api/bookings', [
            'farm_id' => $this->farm->id,
            'service_id' => $this->service->id,
            'scheduled_for' => now()->addDays(3)->toIso8601String(),
            'estimated_hectares' => 3,
        ])->json('data.id');

        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/bookings/$booking/decline", ['reason' => 'No availability.'])
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Declined->value);
    }

    public function test_a_farmer_who_does_not_own_a_booking_cannot_see_it(): void
    {
        Sanctum::actingAs($this->farmer);
        $booking = $this->postJson('/api/bookings', [
            'farm_id' => $this->farm->id,
            'service_id' => $this->service->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'estimated_hectares' => 5,
        ])->json('data.id');

        $strangerFarmer = User::factory()->create();
        $strangerFarmer->assignRole(UserRole::Farmer->value);

        Sanctum::actingAs($strangerFarmer);
        $this->getJson("/api/bookings/$booking")->assertForbidden();
    }

    public function test_review_is_blocked_until_booking_is_completed(): void
    {
        Sanctum::actingAs($this->farmer);
        $booking = $this->postJson('/api/bookings', [
            'farm_id' => $this->farm->id,
            'service_id' => $this->service->id,
            'scheduled_for' => now()->addDay()->toIso8601String(),
            'estimated_hectares' => 2,
        ])->json('data.id');

        $this->postJson("/api/bookings/$booking/review", [
            'rating' => 5,
        ])->assertForbidden();
    }
}
