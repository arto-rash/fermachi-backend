<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Money actions need a confirmed phone.
 *
 * In practice only a legacy row can fail this, since the phone-first flow proves
 * the number before the account exists. The gate stays so the guarantee is
 * enforced rather than assumed.
 */
class PhoneVerificationGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_unverified_member_cannot_place_an_order(): void
    {
        Sanctum::actingAs(User::factory()->phoneUnverified()->create());

        $this->postJson('/api/bookings', [])
            ->assertStatus(403)
            ->assertJsonPath('code', 'phone_unverified');
    }

    public function test_unverified_member_cannot_publish_a_listing(): void
    {
        Sanctum::actingAs(User::factory()->phoneUnverified()->create());

        $this->postJson('/api/provider/listings', [])
            ->assertStatus(403)
            ->assertJsonPath('code', 'phone_unverified');
    }

    public function test_unverified_member_can_still_browse(): void
    {
        Sanctum::actingAs(User::factory()->phoneUnverified()->create());

        // Reads are never gated.
        $this->getJson('/api/bookings')->assertOk();
        $this->getJson('/api/provider/listings')->assertOk();
    }

    public function test_verified_member_passes_the_gate(): void
    {
        // Factory users are phone-verified by default; the gate lets them
        // through (they then hit normal validation, not the 403).
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/bookings', []);

        $this->assertNotSame('phone_unverified', $response->json('code'));
    }

    /**
     * The migration grandfathered every legacy row that had a number on file, so
     * an unconfirmed email must no longer block anyone. This is the regression
     * that would have locked out the whole member base.
     */
    public function test_an_unconfirmed_email_no_longer_blocks_anything(): void
    {
        Sanctum::actingAs(User::factory()->unverified()->create());

        $response = $this->postJson('/api/bookings', []);

        $this->assertNotSame(403, $response->status());
    }
}
