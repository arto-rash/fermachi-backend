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

        // 3. Provider fulfils the order — the bill is the agreed price.
        $this->patchJson("/api/bookings/$orderId/complete", [
            'quantity' => 200,
        ])->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Completed->value)
            ->assertJsonPath('data.final_price', 500);

        // Stock is drawn down.
        $this->goods->refresh();
        $this->assertEquals(800.0, (float) $this->goods->quantity_available);

        // 4. Customer pays — the agreed 500 plus the 5% buyer commission = 525.
        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$orderId/payments", [
            'amount' => 525,
            'method' => 'card',
        ])->assertCreated()
            ->assertJsonPath('data.status', PaymentStatus::Completed->value);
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
        $this->patchJson("/api/bookings/$orderId/complete", [
            'quantity' => 1000,
        ])->assertOk();

        $this->goods->refresh();
        $this->assertEquals(0.0, (float) $this->goods->quantity_available);
        $this->assertSame(ListingStatus::OutOfStock, $this->goods->status);
    }
}
