<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificationGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_unverified_member_cannot_place_an_order(): void
    {
        Sanctum::actingAs(User::factory()->unverified()->create());

        $this->postJson('/api/bookings', [])
            ->assertStatus(403)
            ->assertJsonPath('code', 'email_unverified');
    }

    public function test_unverified_member_cannot_publish_a_listing(): void
    {
        Sanctum::actingAs(User::factory()->unverified()->create());

        $this->postJson('/api/provider/listings', [])
            ->assertStatus(403)
            ->assertJsonPath('code', 'email_unverified');
    }

    public function test_unverified_member_can_still_browse(): void
    {
        Sanctum::actingAs(User::factory()->unverified()->create());

        // Reads are never gated.
        $this->getJson('/api/bookings')->assertOk();
        $this->getJson('/api/provider/listings')->assertOk();
    }

    public function test_verified_member_passes_the_gate(): void
    {
        // Factory users are verified by default; the gate lets them through
        // (they then hit normal validation, not the email_unverified 403).
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/bookings', []);

        $this->assertNotSame('email_unverified', $response->json('code'));
    }
}
