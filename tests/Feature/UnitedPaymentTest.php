<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Farm;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The real card rail: United Payment. Funding is two-phase — checkout returns a
 * redirect URL (processing), then a webhook / client poll re-queries the provider
 * and moves it to held. The HTTP calls are faked; the point is our escrow
 * transitions, not the bank.
 */
class UnitedPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private User $provider;

    private Farm $farm;

    private Listing $listing;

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
            'price' => 50, 'price_unit' => 'per_hour', 'currency' => 'AZN',
        ]);

        // Route escrow through United Payment for this test only (default is stub).
        config([
            'app.payment_provider' => 'united',
            'united_payment.base_url' => 'https://test-vpos.unitedpayment.az/api',
            'united_payment.email' => 'merchant@example.com',
            'united_payment.password' => 'secret',
            'united_payment.partner_id' => '3',
        ]);
    }

    /**
     * Fake the United Payment API with the shapes the test VPOS really returns
     * (13 Nov 2026). `$status` is the detailed status (APPROVED | Pending |
     * DECLINED) and the refund outcome. The plain status call answers "00"
     * whatever the outcome, so it is faked that way to prove it is never used.
     */
    private function fakeUnited(string $status = 'APPROVED'): void
    {
        $ok = $status === 'APPROVED';
        Http::fake([
            '*/auth/' => Http::response(['token' => 'fake.jwt.token'], 200),
            '*/transactions/checkout' => Http::response([
                'clientOrderId' => 'ref', 'status' => 'Pending', 'transactionType' => 'Purchase',
                'transactionId' => 107770, 'url' => 'https://txpgtst.kapitalbank.az/flex?id=22601&password=h1',
            ], 200),
            '*/transaction-status-by-trx-id-detailed' => Http::response([
                'bankOrderId' => '297693', 'status' => $status, 'isReversed' => false, 'refundAmount' => 0,
                'isSuccess' => $ok, 'transactionId' => 107770, 'amount' => 300,
            ], 200),
            '*/transaction-status-by-trx-id' => Http::response(['bankOrderId' => '297693', 'status' => '00', 'orderStatus' => $status], 200),
            '*/transactions/refund' => Http::response(['status' => $status, 'transaction' => 123, 'message' => 'Successful'], 200),
        ]);
    }

    public function test_an_unpaid_checkout_stays_processing(): void
    {
        // What United answered for a checkout nobody had paid yet.
        $this->fakeUnited('Pending');
        [, $paymentId] = $this->fundViaUnited();

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/payments/$paymentId/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', PaymentStatus::Processing->value);
        $this->postJson('/api/payments/united/webhook', ['transactionId' => 107770])->assertOk();
        $this->assertSame(PaymentStatus::Processing->value, Payment::find($paymentId)->status->value);
    }

    /** Accept at the listed price (300), then start funding via United Payment. */
    private function fundViaUnited(): array
    {
        Sanctum::actingAs($this->customer);
        $id = $this->postJson('/api/bookings', [
            'listing_id' => $this->listing->id,
            'farm_id' => $this->farm->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'estimated_hours' => 6,
        ])->json('data.id');

        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/accept")->assertOk();

        Sanctum::actingAs($this->customer);
        $res = $this->postJson("/api/bookings/$id/payments", ['amount' => 300, 'method' => 'card'])->assertCreated();

        return [$id, (int) $res->json('data.id'), $res];
    }

    public function test_checkout_returns_a_redirect_url_and_stays_processing(): void
    {
        $this->fakeUnited();
        [, , $res] = $this->fundViaUnited();

        $res->assertJsonPath('data.status', PaymentStatus::Processing->value)
            ->assertJsonPath('data.provider', 'united')
            ->assertJsonPath('data.checkout_url', 'https://txpgtst.kapitalbank.az/flex?id=22601&password=h1');

        // Not funded yet — the buyer still has to complete the hosted payment.
        $this->assertSame(PaymentStatus::Processing->value, Payment::find($res->json('data.id'))->status->value);
    }

    public function test_confirm_moves_processing_to_held(): void
    {
        $this->fakeUnited();
        [$bookingId, $paymentId] = $this->fundViaUnited();

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/payments/$paymentId/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', PaymentStatus::Held->value);

        // The booking is now funded (escrow held).
        $this->getJson("/api/bookings/$bookingId")->assertOk()->assertJsonPath('data.is_funded', true);
    }

    public function test_webhook_settles_the_payment_by_rechecking_the_provider(): void
    {
        $this->fakeUnited();
        [, $paymentId] = $this->fundViaUnited();

        // Unauthenticated server-to-server call, identified by transactionId.
        $this->postJson('/api/payments/united/webhook', ['transactionId' => 107770])->assertOk();

        $this->assertSame(PaymentStatus::Held->value, Payment::find($paymentId)->status->value);
    }

    public function test_a_declined_status_fails_the_payment(): void
    {
        // Status checks return DECLINED throughout; checkout still yields a URL,
        // so funding starts but confirm() must fail it.
        $this->fakeUnited('DECLINED');
        [, $paymentId] = $this->fundViaUnited();

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/payments/$paymentId/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', PaymentStatus::Failed->value);
    }

    public function test_admin_can_refund_a_held_payment(): void
    {
        $this->fakeUnited();
        [, $paymentId] = $this->fundViaUnited();

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/payments/$paymentId/confirm")->assertJsonPath('data.status', PaymentStatus::Held->value);

        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Admin->value);
        Sanctum::actingAs($admin);

        $this->postJson("/api/payments/$paymentId/refund")
            ->assertOk()
            ->assertJsonPath('data.status', PaymentStatus::Refunded->value);
    }

    public function test_a_gateway_outage_returns_503_and_leaves_no_orphan(): void
    {
        Http::fake([
            '*/auth/' => Http::response(['token' => 'fake.jwt.token'], 200),
            '*/transactions/checkout' => Http::response('upstream down', 500),
        ]);

        Sanctum::actingAs($this->customer);
        $id = $this->postJson('/api/bookings', [
            'listing_id' => $this->listing->id, 'farm_id' => $this->farm->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(), 'estimated_hours' => 6,
        ])->json('data.id');
        Sanctum::actingAs($this->provider);
        $this->patchJson("/api/bookings/$id/accept")->assertOk();

        Sanctum::actingAs($this->customer);
        $this->postJson("/api/bookings/$id/payments", ['amount' => 300, 'method' => 'card'])->assertStatus(503);

        $this->assertSame(0, Payment::where('booking_id', $id)->count());
    }
}
