<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AiConversation;
use App\Models\AiSubscription;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Admin panel: who uses Köməkçi, and its payments. */
class AdminAiTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $trial;

    private User $pro;

    private User $chatOnly;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);

        $this->trial = User::factory()->create(['name' => 'Sınaq', 'ai_trial_started_at' => now()->subDay(), 'ai_premium_until' => now()->addDays(6)]);
        $this->ask($this->trial, 3);

        $this->pro = User::factory()->create(['name' => 'Pulu', 'ai_trial_started_at' => now()->subDays(20), 'ai_premium_until' => now()->addDays(17)]);
        AiSubscription::create(['user_id' => $this->pro->id, 'status' => AiSubscription::ACTIVE, 'masked_pan' => '416974******1778', 'current_period_end' => now()->addDays(17)]);
        $this->payment($this->pro, 2.5, ['purpose' => 'ai_subscription']);
        $this->ask($this->pro, 1);

        // The old chat, before the free week existed.
        $this->chatOnly = User::factory()->create(['name' => 'Köhnə']);
        $this->ask($this->chatOnly, 2);

        User::factory()->create(['name' => 'Heç vaxt']); // never used it
        $this->payment($this->admin, 40, []); // a tractor job's payment
    }

    private function ask(User $u, int $n): void
    {
        $c = AiConversation::create(['user_id' => $u->id, 'title' => 'x']);
        for ($i = 0; $i < $n; $i++) {
            $c->messages()->create(['role' => 'user', 'content' => 'salam']);
            $c->messages()->create(['role' => 'assistant', 'content' => 'salam']);
        }
    }

    private function payment(User $payer, float $amount, array $metadata): Payment
    {
        return Payment::create([
            'payer_id' => $payer->id, 'amount' => $amount, 'commission_amount' => $amount, 'payout_amount' => 0,
            'currency' => 'AZN', 'method' => 'card', 'status' => 'completed', 'processed_at' => now(), 'metadata' => $metadata,
        ]);
    }

    public function test_summary_counts_free_weeks_pro_and_revenue(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/ai/summary')->assertOk()
            ->assertJsonPath('data.users', 3)
            ->assertJsonPath('data.trials.started', 2)
            ->assertJsonPath('data.trials.active', 1)
            ->assertJsonPath('data.pro.active', 1)
            ->assertJsonPath('data.revenue.total', 2.5)
            ->assertJsonPath('data.questions.last_7_days', 6)
            ->assertJsonCount(1, 'data.recent_payments');
    }

    public function test_users_lists_everyone_who_used_it_with_their_access(): void
    {
        Sanctum::actingAs($this->admin);

        $rows = collect($this->getJson('/api/admin/ai/users')->assertOk()->json('data'))->keyBy('name');
        $this->assertEqualsCanonicalizing(['Sınaq', 'Pulu', 'Köhnə'], $rows->keys()->all());
        $this->assertSame('trial', $rows['Sınaq']['access']);
        $this->assertSame(3, $rows['Sınaq']['questions_total']);
        $this->assertSame('pro', $rows['Pulu']['access']);
        $this->assertSame(2.5, $rows['Pulu']['paid']);
        $this->assertTrue($rows['Pulu']['subscription']['renews']);
        $this->assertSame('none', $rows['Köhnə']['access']);

        $this->getJson('/api/admin/ai/users?access=pro')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Pulu');
        $this->getJson('/api/admin/ai/users?access=none')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Köhnə');
        $this->getJson('/api/admin/ai/users?q=Sına')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_payments_filter_by_purpose(): void
    {
        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/payments?purpose=ai')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.purpose', 'ai_subscription');
        $this->getJson('/api/admin/payments?purpose=booking')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/payments')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_members_cannot_see_it(): void
    {
        $member = User::factory()->create();
        $member->assignRole(UserRole::Member->value);
        Sanctum::actingAs($member);

        $this->getJson('/api/admin/ai/summary')->assertForbidden();
        $this->getJson('/api/admin/ai/users')->assertForbidden();
    }
}
