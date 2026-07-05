<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\ListingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderFlowTest extends TestCase
{
    use RefreshDatabase;

    protected User $customer;

    protected User $provider;

    protected Listing $goods;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->customer = User::factory()->create();
        $this->customer->assignRole(UserRole::Member->value);

        $this->provider = User::factory()->create();
        $this->provider->assignRole(UserRole::Member->value);

        $this->goods = Listing::factory()->goods()->create([
            'provider_id' => $this->provider->id,
            'price' => 2.5,
            'price_unit' => 'per_kg',
            'unit' => 'kg',
            'quantity_available' => 1000,
            'currency' => 'AZN',
        ]);
    }

    public function test_goods_order_flows_from_pending_to_paid_and_draws_down_stock(): void
    {
        // 1. Customer places a quantity-based order — no scheduling.
        Sanctum::actingAs($this->customer);

        $create = $this->postJson('/api/bookings', [
            'listing_id' => $this->goods->id,
            'quantity' => 200,
        ])->assertCreated();

        $orderId = $create->json('data.id');
        $this->assertSame('order', $create->json('data.kind'));
        $this->assertEquals(BookingStatus::Pending->value, $create->json('data.status'));
        // per_kg × quantity = 2.5 × 200
        $this->assertSame(500.0, (float) $create->json('data.quoted_price'));

        // 2. Provider confirms the order (no start/in-progress step for goods).
        // Confirming at the listed price locks the agreement.
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$orderId/accept")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value)
            ->assertJsonPath('data.agreed_price', 500);

        // 3. Customer funds escrow upfront: 510 (500 base + 2% buyer fee), HELD.
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$orderId/payments", [
            'amount' => 510,
            'method' => 'card',
        ])->assertCreated()
            ->assertJsonPath('data.status', PaymentStatus::Held->value);

        // 4. Provider marks the order fulfilled — NOT complete until the buyer
        // confirms receipt (status stays accepted).
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$orderId/complete", [
            'quantity' => 200,
        ])->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value);

        // Still funded, not yet paid out, stock not yet drawn down.
        $this->goods->refresh();
        $this->assertEquals(1000.0, (float) $this->goods->quantity_available);

        // 5. Buyer confirms the order is done → completed + escrow auto-released.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$orderId/confirm-done")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Completed->value)
            ->assertJsonPath('data.final_price', 500);

        // Stock drawn down + the held payment is now released to the provider.
        $this->goods->refresh();
        $this->assertEquals(800.0, (float) $this->goods->quantity_available);
        $this->assertDatabaseHas('payments', [
            'booking_id' => $orderId,
            'payee_id' => $this->provider->id,
            'status' => PaymentStatus::Completed->value,
        ]);
    }

    public function test_start_is_rejected_for_goods_orders(): void
    {
        Sanctum::actingAs($this->customer);
        $orderId = $this->postJson('/api/bookings', [
            'listing_id' => $this->goods->id,
            'quantity' => 50,
        ])->json('data.id');

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$orderId/accept")->assertOk();

        // Orders have no in-progress step.
        $this->patchJson("/api/bookings/$orderId/start")->assertForbidden();
    }

    public function test_ordering_more_than_stock_marks_listing_out_of_stock(): void
    {
        Sanctum::actingAs($this->customer);
        $orderId = $this->postJson('/api/bookings', [
            'listing_id' => $this->goods->id,
            'quantity' => 1000,
        ])->json('data.id');

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$orderId/accept")->assertOk();

        // Fund (agreed 2.5 × 1000 = 2500 base + 2% buyer fee = 2550), provider
        // marks done, buyer confirms → completed and stock drawn down.
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$orderId/payments", ['amount' => 2550, 'method' => 'card'])->assertCreated();
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$orderId/complete", ['quantity' => 1000])->assertOk();
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$orderId/confirm-done")->assertOk();

        $this->goods->refresh();
        $this->assertEquals(0.0, (float) $this->goods->quantity_available);
        $this->assertSame(ListingStatus::OutOfStock, $this->goods->status);
    }
}
