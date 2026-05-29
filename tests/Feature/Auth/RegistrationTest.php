<?php

namespace Tests\Feature\Auth;

use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_a_farmer_can_register_and_receive_a_token(): void
    {
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Test Farmer',
            'email' => 'farmer.test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => 'farmer',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'roles']]);

        $this->assertDatabaseHas('users', ['email' => 'farmer.test@example.com']);
    }

    public function test_login_returns_a_token_for_valid_credentials(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Test Owner',
            'email' => 'owner.test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'role' => 'owner',
        ])->assertCreated();

        $response = $this->postJson('/api/auth/login', [
            'email' => 'owner.test@example.com',
            'password' => 'password',
        ]);

        $response->assertOk()->assertJsonStructure(['token', 'user']);
    }

    public function test_login_rejects_bad_credentials(): void
    {
        $response = $this->postJson('/api/auth/login', [
            'email' => 'nobody@example.com',
            'password' => 'wrong',
        ]);

        $response->assertStatus(422);
    }
}
