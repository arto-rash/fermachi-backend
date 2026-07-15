<?php

namespace Tests\Feature\Auth;

use App\Models\PhoneVerification;
use App\Models\User;
use App\Services\Sms\ArraySmsDriver;
use App\Services\Sms\SmsDriver;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The one-time code flow, and the limits that keep it from being expensive.
 *
 * Several of these assert `$sms->count() === 0`. Each one is a paid message that
 * did not get bought.
 */
class OtpFlowTest extends TestCase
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

    private function requestCode(string $phone = '+994501234567', string $purpose = 'register')
    {
        return $this->postJson('/api/auth/otp/request', ['phone' => $phone, 'purpose' => $purpose]);
    }

    private function codeFromSms(): string
    {
        preg_match('/(\d{6})/', $this->sms->last()['text'], $m);

        return $m[1];
    }

    public function test_requesting_a_code_sends_one_sms(): void
    {
        $this->requestCode()
            ->assertOk()
            ->assertJsonPath('sent', true)
            ->assertJsonStructure(['sent', 'expires_in', 'resend_in']);

        $this->assertSame(1, $this->sms->count());
        $this->assertSame('+994501234567', $this->sms->last()['to']);
        $this->assertMatchesRegularExpression('/^Fermachi tesdiq kodu: \d{6}$/', $this->sms->last()['text']);
    }

    /** The code is a secret: a database dump must not hand out live ones. */
    public function test_the_code_is_stored_hashed(): void
    {
        $this->requestCode();

        $row = PhoneVerification::first();

        $this->assertNotSame($this->codeFromSms(), $row->code_hash);
        $this->assertTrue(password_verify($this->codeFromSms(), $row->code_hash));
    }

    public function test_answering_the_code_returns_a_token(): void
    {
        $this->requestCode();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+994501234567',
            'code' => $this->codeFromSms(),
            'purpose' => 'register',
        ])->assertOk()->assertJsonStructure(['token', 'expires_in']);
    }

    public function test_a_wrong_code_is_rejected(): void
    {
        $this->requestCode();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+994501234567',
            'code' => '000000',
            'purpose' => 'register',
        ])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_an_expired_code_is_rejected(): void
    {
        $this->requestCode();
        $code = $this->codeFromSms();

        $this->travel(config('sms.otp.ttl') + 1)->seconds();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+994501234567',
            'code' => $code,
            'purpose' => 'register',
        ])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    public function test_the_code_burns_after_too_many_wrong_attempts(): void
    {
        $this->requestCode();
        $code = $this->codeFromSms();

        for ($i = 0; $i < config('sms.otp.max_attempts'); $i++) {
            $this->postJson('/api/auth/otp/verify', [
                'phone' => '+994501234567',
                'code' => '000000',
                'purpose' => 'register',
            ])->assertStatus(422);
        }

        // Even the right code is dead now: brute force cannot outlast the cap.
        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+994501234567',
            'code' => $code,
            'purpose' => 'register',
        ])->assertStatus(422);
    }

    public function test_only_the_newest_code_works(): void
    {
        $this->requestCode();
        $first = $this->codeFromSms();

        $this->travel(config('sms.otp.resend_cooldown') + 1)->seconds();
        $this->requestCode();

        $this->postJson('/api/auth/otp/verify', [
            'phone' => '+994501234567',
            'code' => $first,
            'purpose' => 'register',
        ])->assertStatus(422);
    }

    public function test_a_resend_inside_the_cooldown_is_refused_and_sends_nothing(): void
    {
        $this->requestCode()->assertOk();

        $this->requestCode()->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->assertSame(1, $this->sms->count(), 'The cooldown must stop a second paid SMS.');
    }

    public function test_a_number_cannot_be_texted_more_than_the_daily_cap(): void
    {
        $cap = config('sms.otp.max_sends_per_day');

        // Space the requests out so the cooldown and the hourly cap are not what
        // stops us; the daily cap is what is under test.
        for ($i = 0; $i < $cap; $i++) {
            $this->travel(2)->hours();
            $this->requestCode()->assertOk();
        }

        $this->travel(2)->hours();
        $this->requestCode()->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->assertSame($cap, $this->sms->count());
    }

    public function test_registering_a_taken_number_sends_nothing(): void
    {
        User::factory()->create(['phone' => '+994501234567']);

        $this->requestCode()->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->assertSame(0, $this->sms->count(), 'A taken number must not cost an SMS.');
    }

    public function test_a_non_azerbaijani_number_is_refused_before_any_sms(): void
    {
        $this->postJson('/api/auth/otp/request', ['phone' => '+905321234567', 'purpose' => 'register'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertSame(0, $this->sms->count());
    }

    /**
     * Resetting an unknown number answers exactly like a known one, so the
     * endpoint cannot be used to find out who has an account. It also sends
     * nothing, so probing is free for us and useless to them.
     */
    public function test_password_reset_for_an_unknown_number_says_nothing_and_sends_nothing(): void
    {
        $this->requestCode('+994559999999', 'password_reset')
            ->assertOk()
            ->assertJsonPath('sent', true);

        $this->assertSame(0, $this->sms->count());
    }

    public function test_password_reset_for_a_known_number_sends_a_code(): void
    {
        User::factory()->create(['phone' => '+994501234567']);

        $this->requestCode('+994501234567', 'password_reset')->assertOk();

        $this->assertSame(1, $this->sms->count());
    }

    /** A reset code must not be able to create an account, or vice versa. */
    public function test_a_token_is_bound_to_its_purpose(): void
    {
        User::factory()->create(['phone' => '+994501234567']);
        $this->requestCode('+994501234567', 'password_reset');

        $token = $this->postJson('/api/auth/otp/verify', [
            'phone' => '+994501234567',
            'code' => $this->codeFromSms(),
            'purpose' => 'password_reset',
        ])->assertOk()->json('token');

        $this->postJson('/api/auth/register', [
            'name' => 'Impostor',
            'phone' => '+994557654321',
            'otp_token' => $token,
            'password' => 'password',
            'password_confirmation' => 'password',
            'accept_terms' => true,
        ])->assertStatus(422);
    }

    public function test_an_unknown_purpose_is_rejected(): void
    {
        $this->postJson('/api/auth/otp/request', [
            'phone' => '+994501234567',
            'purpose' => 'free_sms_please',
        ])->assertStatus(422)->assertJsonValidationErrors('purpose');

        $this->assertSame(0, $this->sms->count());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
