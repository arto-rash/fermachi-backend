<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DeviceTokenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function member(): User
    {
        $u = User::factory()->create();
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    public function test_a_token_moves_to_whoever_signs_in_on_the_device(): void
    {
        [$a, $b] = [$this->member(), $this->member()];

        Sanctum::actingAs($a);
        $this->postJson('/api/device-tokens', ['token' => 'phone-1', 'platform' => 'android'])->assertCreated();

        Sanctum::actingAs($b);
        $this->postJson('/api/device-tokens', ['token' => 'phone-1', 'platform' => 'android'])->assertCreated();

        $this->assertDatabaseMissing('device_tokens', ['user_id' => $a->id, 'token' => 'phone-1']);
        $this->assertDatabaseHas('device_tokens', ['user_id' => $b->id, 'token' => 'phone-1']);
    }

    public function test_a_member_can_remove_their_token(): void
    {
        $a = $this->member();
        Sanctum::actingAs($a);
        $id = $this->postJson('/api/device-tokens', ['token' => 'phone-2', 'platform' => 'ios'])->json('data.id');

        $this->deleteJson("/api/device-tokens/{$id}")->assertNoContent();
        $this->assertDatabaseMissing('device_tokens', ['token' => 'phone-2']);
    }
}
