<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function member(array $attrs = []): User
    {
        $u = User::factory()->create($attrs);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    public function test_member_can_delete_account_when_nothing_is_pending(): void
    {
        $user = $this->member(['name' => 'Real Name', 'phone' => '+994501112233']);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/auth/account')->assertOk();

        $user->refresh();
        $this->assertFalse((bool) $user->is_active);
        $this->assertNotSame('Real Name', $user->name);
        $this->assertNull($user->phone);
        // Soft-deleted: the row is kept (financial history references it) but
        // drops out of every normal query.
        $this->assertNotNull($user->deleted_at);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertNull(User::find($user->id));
        $this->assertNotNull(User::withTrashed()->find($user->id));
    }

    /** History (payments/bookings) still resolves a soft-deleted user, as the
     *  scrubbed "Deleted user", via the withTrashed() relations. */
    public function test_history_still_resolves_a_deleted_user(): void
    {
        $user = $this->member(['name' => 'Seller']);
        $payment = Payment::factory()->create(['payer_id' => $user->id]);

        $user->delete();

        $this->assertNull(User::find($user->id));
        $this->assertSame($user->id, $payment->fresh()->payer?->id);
    }

    public function test_delete_is_blocked_with_an_active_booking(): void
    {
        $user = $this->member();
        Booking::factory()->create([
            'customer_id' => $user->id,
            'status' => BookingStatus::InProgress->value,
        ]);
        Sanctum::actingAs($user);

        $this->deleteJson('/api/auth/account')->assertStatus(422);

        $this->assertTrue((bool) $user->fresh()->is_active);
    }

    public function test_billing_lists_only_the_members_own_payments(): void
    {
        $user = $this->member();
        $other = $this->member();
        Payment::factory()->create(['payer_id' => $user->id, 'amount' => 25]);
        Payment::factory()->create(['payer_id' => $other->id, 'amount' => 99]);

        Sanctum::actingAs($user);
        $this->getJson('/api/billing')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.amount', 25);
    }
}
