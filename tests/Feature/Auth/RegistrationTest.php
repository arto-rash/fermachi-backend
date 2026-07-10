<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Notification::fake();
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Test Member',
            'email' => 'member.test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'accept_terms' => true,
        ], $overrides);
    }

    public function test_a_user_can_register_and_receive_a_token(): void
    {
        $response = $this->postJson('/api/auth/register', $this->payload());

        $response->assertCreated()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'email', 'roles', 'email_verified']])
            ->assertJsonPath('user.roles', ['member'])
            ->assertJsonPath('user.email_verified', false);

        $this->assertDatabaseHas('users', ['email' => 'member.test@example.com']);

        $user = User::where('email', 'member.test@example.com')->first();
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertNull($user->email_verified_at);
    }

    public function test_registration_requires_accepting_the_terms(): void
    {
        $response = $this->postJson('/api/auth/register', $this->payload(['accept_terms' => false]));

        $response->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        $this->assertDatabaseMissing('users', ['email' => 'member.test@example.com']);
    }

    public function test_registration_sends_the_confirmation_email(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $user = User::where('email', 'member.test@example.com')->first();
        Notification::assertSentTo($user, VerifyEmailNotification::class);
    }

    public function test_registration_stores_the_chosen_locale(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['locale' => 'ru']))->assertCreated();

        $this->assertDatabaseHas('users', [
            'email' => 'member.test@example.com',
            'locale' => 'ru',
        ]);
    }

    public function test_registration_defaults_locale_to_azerbaijani(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $this->assertDatabaseHas('users', [
            'email' => 'member.test@example.com',
            'locale' => 'az',
        ]);
    }

    public function test_check_flags_a_taken_email_and_phone(): void
    {
        User::factory()->create(['email' => 'taken@example.com', 'phone' => '+994501112233']);

        $this->postJson('/api/auth/check', [
            'email' => 'taken@example.com',
            'phone' => '+994501112233',
        ])->assertStatus(422)->assertJsonValidationErrors(['email', 'phone']);
    }

    public function test_check_passes_a_free_email_and_phone(): void
    {
        $this->postJson('/api/auth/check', [
            'email' => 'free@example.com',
            'phone' => '+994557778899',
        ])->assertOk()->assertJsonPath('available', true);
    }

    public function test_login_returns_a_token_for_valid_credentials(): void
    {
        $this->postJson('/api/auth/register', $this->payload([
            'email' => 'member2.test@example.com',
        ]))->assertCreated();

        $response = $this->postJson('/api/auth/login', [
            'email' => 'member2.test@example.com',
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
