<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\MetricEvent;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Staff and test accounts stay out of the admin counts, stats and exports. */
class AdminTestAccountsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $real;

    private User $tester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->admin = User::factory()->create(['is_test' => true]);
        $this->admin->assignRole(UserRole::Admin->value);
        $this->real = User::factory()->create(['name' => 'Real Fermer']);
        $this->real->assignRole(UserRole::Member->value);
        $this->tester = User::factory()->create(['name' => 'Test Fermer', 'is_test' => true]);
        $this->tester->assignRole(UserRole::Member->value);
        Sanctum::actingAs($this->admin);
    }

    public function test_the_users_list_keeps_test_accounts_in_their_own_tab(): void
    {
        $names = fn (string $q) => collect($this->getJson('/api/admin/users'.$q)->assertOk()->json('data'))->pluck('name')->all();

        foreach (['', '?status=all'] as $q) {
            $this->assertContains('Real Fermer', $names($q));
            $this->assertNotContains('Test Fermer', $names($q));
            $this->assertNotContains($this->admin->name, $names($q));
        }
        $this->assertEqualsCanonicalizing([$this->admin->name, 'Test Fermer'], $names('?status=test'));
    }

    public function test_bookings_payments_and_stats_leave_test_accounts_out(): void
    {
        $realJob = Booking::factory()->create(['customer_id' => $this->real->id]);
        Booking::factory()->create(['customer_id' => $this->tester->id]);
        Payment::factory()->create(['payer_id' => $this->real->id, 'booking_id' => $realJob->id, 'amount' => 100, 'status' => 'completed']);
        Payment::factory()->create(['payer_id' => $this->tester->id, 'booking_id' => null, 'amount' => 999, 'status' => 'completed']);

        $this->getJson('/api/admin/bookings')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $realJob->id);
        $this->getJson('/api/admin/payments')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.totals.completed.amount', 100);

        $stats = $this->getJson('/api/admin/stats')->assertOk();
        $stats->assertJsonPath('users.total', User::where('is_active', true)->count() - 2)
            ->assertJsonPath('bookings.total', 1);
        $this->assertEquals(100, $stats->json('payments.completed_total'));
    }

    public function test_traffic_leaves_out_every_device_a_test_account_used(): void
    {
        // The same phone, before and after signing in as a test account.
        MetricEvent::create(['type' => MetricEvent::TYPE_VISIT, 'visitor_id' => 'phone-of-tester', 'platform' => 'web']);
        MetricEvent::create(['type' => MetricEvent::TYPE_VISIT, 'visitor_id' => 'phone-of-tester', 'user_id' => $this->tester->id, 'platform' => 'web']);
        MetricEvent::create(['type' => MetricEvent::TYPE_VISIT, 'visitor_id' => 'real-phone', 'user_id' => $this->real->id, 'platform' => 'web']);
        MetricEvent::create(['type' => MetricEvent::TYPE_VISIT, 'visitor_id' => 'guest', 'platform' => 'mobile']);

        $this->getJson('/api/admin/stats/traffic?granularity=hour')->assertOk()
            ->assertJsonPath('totals.visits', 2)->assertJsonPath('totals.visitors', 2);
        $this->getJson('/api/admin/stats/visitors')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_an_admin_can_mark_and_unmark_a_test_account(): void
    {
        $this->patchJson("/api/admin/users/{$this->real->id}/test", ['is_test' => true])->assertOk()->assertJsonPath('data.is_test', true);
        $this->assertTrue($this->real->fresh()->is_test);

        $this->patchJson("/api/admin/users/{$this->real->id}/test", ['is_test' => false])->assertOk();
        $this->assertFalse($this->real->fresh()->is_test);

        $member = User::factory()->create();
        $member->assignRole(UserRole::Member->value);
        Sanctum::actingAs($member);
        $this->patchJson("/api/admin/users/{$this->real->id}/test", ['is_test' => true])->assertForbidden();
    }
}
