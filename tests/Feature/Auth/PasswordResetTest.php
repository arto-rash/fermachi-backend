<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Sms\ArraySmsDriver;
use App\Services\Sms\SmsDriver;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Resetting a password over SMS. With email optional, this is the only recovery
 * path that works for every member.
 */
class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private ArraySmsDriver $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        $this->sms = new ArraySmsDriver;
        $this->app->instance(SmsDriver::class, $this->sms);
    }

    private function resetToken(string $phone): string
    {
        $this->postJson('/api/auth/otp/request', ['phone' => $phone, 'purpose' => 'password_reset'])
            ->assertOk();

        preg_match('/(\d{6})/', $this->sms->last()['text'], $m);

        return $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => $m[1],
            'purpose' => 'password_reset',
        ])->assertOk()->json('token');
    }

    public function test_a_member_can_reset_their_password_with_an_sms_code(): void
    {
        $user = User::factory()->create(['phone' => '+994501234567']);

        $this->postJson('/api/auth/password/reset', [
            'phone' => '+994501234567',
            'otp_token' => $this->resetToken('+994501234567'),
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));

        $this->postJson('/api/auth/login', [
            'phone' => '+994501234567',
            'password' => 'new-password',
        ])->assertOk();
    }

    /**
     * A reset is what happens when someone else may be in the account. Leaving
     * their sessions alive would defeat the point.
     */
    public function test_resetting_revokes_every_existing_session(): void
    {
        $user = User::factory()->create(['phone' => '+994501234567']);
        $user->createToken('phone')->plainTextToken;
        $user->createToken('laptop')->plainTextToken;

        $this->assertSame(2, $user->tokens()->count());

        $this->postJson('/api/auth/password/reset', [
            'phone' => '+994501234567',
            'otp_token' => $this->resetToken('+994501234567'),
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_a_reset_needs_a_real_token(): void
    {
        $user = User::factory()->create(['phone' => '+994501234567']);

        $this->postJson('/api/auth/password/reset', [
            'phone' => '+994501234567',
            'otp_token' => 'made-up',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertStatus(422)->assertJsonValidationErrors('otp_token');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_a_token_cannot_reset_a_different_number(): void
    {
        User::factory()->create(['phone' => '+994501234567']);
        $victim = User::factory()->create(['phone' => '+994557654321']);

        $token = $this->resetToken('+994501234567');

        $this->postJson('/api/auth/password/reset', [
            'phone' => '+994557654321',
            'otp_token' => $token,
            'password' => 'hijacked',
            'password_confirmation' => 'hijacked',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('password', $victim->fresh()->password));
    }

    public function test_a_reset_token_cannot_be_spent_twice(): void
    {
        User::factory()->create(['phone' => '+994501234567']);
        $token = $this->resetToken('+994501234567');

        $this->postJson('/api/auth/password/reset', [
            'phone' => '+994501234567',
            'otp_token' => $token,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertOk();

        $this->postJson('/api/auth/password/reset', [
            'phone' => '+994501234567',
            'otp_token' => $token,
            'password' => 'again-password',
            'password_confirmation' => 'again-password',
        ])->assertStatus(422);
    }

    public function test_a_reset_requires_a_long_enough_password(): void
    {
        User::factory()->create(['phone' => '+994501234567']);

        $this->postJson('/api/auth/password/reset', [
            'phone' => '+994501234567',
            'otp_token' => $this->resetToken('+994501234567'),
            'password' => 'short',
            'password_confirmation' => 'short',
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    }
}
