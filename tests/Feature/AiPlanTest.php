<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AiConversation;
use App\Models\AiSubscription;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\AiPlanNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Köməkçi access: the free week once, Pro by card, monthly renewal. */
class AiPlanTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Notification::fake();
        Queue::fake();
        config(['ai.trial_days' => 7, 'ai.pro_price' => 5, 'ai.pro_first_price' => 2.5, 'ai.pro_period_days' => 30, 'ai.pro_grace_days' => 3]);
        $this->user = User::factory()->create(['phone_verified_at' => now()]);
        $this->user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($this->user);
    }

    private function send(): \Illuminate\Testing\TestResponse
    {
        // A fresh user, as a real request would load it.
        Sanctum::actingAs($this->user->fresh());
        $conv = AiConversation::firstOrCreate(['user_id' => $this->user->id]);

        return $this->postJson("/api/ai/conversations/{$conv->id}/messages", ['content' => 'Salam']);
    }

    public function test_without_a_trial_or_pro_the_assistant_asks_for_pro(): void
    {
        $this->send()->assertStatus(402)->assertJsonPath('message', __('messages.ai_pro_required'));
        $this->getJson('/api/ai/plan')->assertOk()
            ->assertJsonPath('data.access', 'none')
            ->assertJsonPath('data.can_start_trial', true)
            ->assertJsonPath('data.next_price', 2.5)
            ->assertJsonPath('data.price', 5);
    }

    public function test_the_free_week_starts_once(): void
    {
        $this->postJson('/api/ai/plan/trial')->assertOk()->assertJsonPath('data.access', 'trial')->assertJsonPath('data.can_start_trial', false);
        $this->send()->assertStatus(202);
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $this->user->fresh()->ai_premium_until->timestamp, 5);

        $this->postJson('/api/ai/plan/trial')->assertStatus(409);

        // After the week, the Pro screen; the trial does not come back.
        $this->travel(8)->days();
        $this->send()->assertStatus(402);
        $this->getJson('/api/ai/plan')->assertJsonPath('data.access', 'none')->assertJsonPath('data.can_start_trial', false);
    }

    public function test_pro_first_month_is_half_price_then_full(): void
    {
        $this->postJson('/api/ai/plan/subscribe')->assertCreated()->assertJsonPath('data.amount', 2.5);
        $this->getJson('/api/ai/plan')->assertJsonPath('data.access', 'pro')
            ->assertJsonPath('data.next_price', 5)
            ->assertJsonPath('data.subscription.renews', true)
            ->assertJsonPath('data.subscription.card', '416973******6542');
        $this->send()->assertStatus(202);
        $this->assertSame('completed', Payment::first()->status->value);
    }

    public function test_paying_during_the_trial_adds_the_month_after_it(): void
    {
        $this->postJson('/api/ai/plan/trial')->assertOk();
        $trialEnd = $this->user->fresh()->ai_premium_until;
        $this->postJson('/api/ai/plan/subscribe')->assertCreated();

        $this->assertEqualsWithDelta($trialEnd->copy()->addDays(30)->timestamp, $this->user->fresh()->ai_premium_until->timestamp, 5);
    }

    public function test_united_checkout_saves_the_card_and_settles_once(): void
    {
        config([
            'app.payment_provider' => 'united',
            'united_payment.base_url' => 'https://test-vpos.unitedpayment.az/api',
            'united_payment.email' => 'merchant@example.com',
            'united_payment.password' => 'secret',
        ]);
        Http::fake([
            '*/auth/' => Http::response(['token' => 'jwt'], 200),
            '*/transactions/checkout' => function ($request) {
                $this->assertTrue($request['addCard']);
                $this->assertSame(2.5, (float) $request['amount']);

                return Http::response(['status' => 'Pending', 'transactionId' => 555, 'url' => 'https://e-commerce.kapitalbank.az/flex?id=1'], 200);
            },
            '*/transaction-status-by-trx-id-detailed' => Http::response(['status' => 'APPROVED', 'isSuccess' => true, 'transactionId' => 555], 200),
            '*/KapitalBank/GetCustomerCards' => Http::response([['memberId' => (string) $this->user->id, 'cardUID' => 'CARD-1', 'maskedPan' => '523915XXXXXX3468', 'brand' => 'MC']], 200),
        ]);

        $res = $this->postJson('/api/ai/plan/subscribe')->assertCreated()
            ->assertJsonPath('data.checkout_url', 'https://e-commerce.kapitalbank.az/flex?id=1');
        $this->getJson('/api/ai/plan')->assertJsonPath('data.access', 'none');

        // The return page and the webhook both confirm; Pro is added once.
        $id = $res->json('data.id');
        $this->postJson("/api/payments/$id/confirm")->assertOk();
        $this->postJson('/api/payments/united/webhook', ['transactionId' => 555])->assertOk();

        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $this->user->fresh()->ai_premium_until->timestamp, 5);
        $sub = AiSubscription::first();
        $this->assertSame('CARD-1', $sub->card_uid);
        $this->assertSame('523915XXXXXX3468', $sub->masked_pan);
        $this->assertSame('completed', Payment::find($id)->status->value);
    }

    public function test_the_month_renews_from_the_saved_card(): void
    {
        $this->postJson('/api/ai/plan/subscribe')->assertCreated();
        $this->travel(31)->days();

        $this->artisan('ai:plan-sweep')->assertSuccessful();

        $this->assertSame(2, Payment::count());
        $this->assertSame(5.0, (float) Payment::latest('id')->first()->amount);
        $this->assertTrue($this->user->fresh()->ai_premium_until->isFuture());
        Notification::assertSentTo($this->user, AiPlanNotification::class, fn ($n) => $n->type === 'ai_pro_renewed');
    }

    public function test_a_declined_renewal_gives_grace_days_then_ends(): void
    {
        $this->postJson('/api/ai/plan/subscribe')->assertCreated();
        AiSubscription::first()->update(['card_uid' => 'CARD-1']);
        config(['app.payment_provider' => 'united', 'united_payment.email' => 'm@example.com', 'united_payment.password' => 'x']);
        Http::fake([
            '*/auth/' => Http::response(['token' => 'jwt'], 200),
            '*/purchase-with-saved-card-recurring' => Http::response(['status' => 'DECLINED'], 200),
        ]);

        $this->travel(31)->days();
        $this->artisan('ai:plan-sweep')->assertSuccessful();
        $this->assertSame('past_due', AiSubscription::first()->status);
        $this->send()->assertStatus(202); // still on during the grace days
        Notification::assertSentTo($this->user, AiPlanNotification::class, fn ($n) => $n->type === 'ai_pro_payment_failed');

        $this->travel(3)->days();
        $this->artisan('ai:plan-sweep')->assertSuccessful();
        $this->assertSame('expired', AiSubscription::first()->status);
        $this->travel(1)->days();
        $this->send()->assertStatus(402);
    }

    public function test_cancelling_keeps_pro_to_the_end_and_does_not_charge_again(): void
    {
        $this->postJson('/api/ai/plan/subscribe')->assertCreated();
        $this->postJson('/api/ai/plan/cancel')->assertOk()->assertJsonPath('data.subscription.renews', false)->assertJsonPath('data.access', 'pro');

        $this->travel(31)->days();
        $this->artisan('ai:plan-sweep')->assertSuccessful();

        $this->assertSame(1, Payment::count());
        $this->getJson('/api/ai/plan')->assertJsonPath('data.access', 'none');
    }

    public function test_the_trial_reminder_goes_out_a_day_before(): void
    {
        $this->postJson('/api/ai/plan/trial')->assertOk();
        $this->travel(6)->days();
        $this->travel(30)->minutes();

        $this->artisan('ai:plan-sweep')->assertSuccessful();

        Notification::assertSentTo($this->user, AiPlanNotification::class, fn ($n) => $n->type === 'ai_trial_ending');
    }
}
