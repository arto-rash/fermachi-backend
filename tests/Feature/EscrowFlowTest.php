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

/**
 * Escrow: the buyer funds upfront (held), the payout is released only once BOTH
 * sides confirm the job is done, and cancelling a funded order refunds the buyer.
 */
class EscrowFlowTest extends TestCase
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

    /** Accept at the listed price (300), then fund escrow (306 held: 300 base + 2% buyer fee). */
    protected function fundedBooking(): int
    {
        Sanctum::actingAs($this->customer);
        $id = $this->postJson('/api/bookings', [
            'listing_id' => $this->listing->id,
            'farm_id' => $this->farm->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'estimated_hours' => 6,
        ])->json('data.id');

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/accept")->assertOk(); // agreed at 300

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$id/payments", ['amount' => 306, 'method' => 'cash'])
            ->assertCreated()
            ->assertJsonPath('data.status', PaymentStatus::Held->value);

        return $id;
    }

    public function test_a_booking_cannot_be_funded_twice(): void
    {
        $id = $this->fundedBooking();

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$id/payments", ['amount' => 306, 'method' => 'cash'])
            ->assertForbidden();
    }

    public function test_customer_cannot_confirm_done_before_the_provider_marks_it_done(): void
    {
        $id = $this->fundedBooking();

        Sanctum::actingAs($this->provider);
        $this->travelTo(now()->addDays(2)->subHour());
        $this->patchJson("/api/bookings/$id/start")->assertOk();

        // Provider hasn't marked it done yet → the customer can't confirm/release.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$id/confirm-done")->assertForbidden();
    }

    public function test_payout_is_released_only_after_both_confirm(): void
    {
        $id = $this->fundedBooking();

        Sanctum::actingAs($this->provider);
        $this->travelTo(now()->addDays(2)->subHour());
        $this->patchJson("/api/bookings/$id/start")->assertOk();
        $this->patchJson("/api/bookings/$id/complete")->assertOk();

        // Provider confirmed, customer hasn't → money is still HELD, not released.
        $this->assertDatabaseHas('payments', ['booking_id' => $id, 'status' => PaymentStatus::Held->value]);
        $this->assertDatabaseMissing('payments', ['booking_id' => $id, 'status' => PaymentStatus::Completed->value]);

        // Customer confirms → completed + released, payout net of the 20% seller cut.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$id/confirm-done")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Completed->value);
        $this->assertDatabaseHas('payments', [
            'booking_id' => $id,
            'status' => PaymentStatus::Completed->value,
            'payout_amount' => 240, // 300 − 20%
        ]);
    }

    public function test_cancelling_a_funded_booking_refunds_the_buyer(): void
    {
        $id = $this->fundedBooking();

        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$id/cancel", ['reason' => 'Changed my mind.'])
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Cancelled->value);

        // The held escrow is refunded — nothing stays held or released.
        $this->assertDatabaseHas('payments', ['booking_id' => $id, 'status' => PaymentStatus::Refunded->value]);
        $this->assertDatabaseMissing('payments', ['booking_id' => $id, 'status' => PaymentStatus::Held->value]);
    }
}
