<?php

namespace Tests\Feature\Auth;

use App\Models\PhoneVerification;
use App\Models\User;
use App\Services\Sms\ArraySmsDriver;
use App\Services\Sms\SmsDriver;
use App\Support\AzPhone;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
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

    /** Walk the real flow: ask for a code, read it out of the SMS, answer it. */
    private function verifiedToken(string $phone = '+994501234567'): string
    {
        $this->postJson('/api/auth/otp/request', ['phone' => $phone, 'purpose' => 'register'])
            ->assertOk();

        return $this->postJson('/api/auth/otp/verify', [
            'phone' => $phone,
            'code' => $this->codeFromSms(),
            'purpose' => 'register',
        ])->assertOk()->json('token');
    }

    private function codeFromSms(): string
    {
        preg_match('/(\d{6})/', $this->sms->last()['text'], $m);

        return $m[1];
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        $payload = array_merge([
            'name' => 'Test Member',
            'phone' => '+994501234567',
            'password' => 'password',
            'password_confirmation' => 'password',
            'accept_terms' => true,
        ], $overrides);

        // Lazily: a test that brings its own token must not also burn a code,
        // or the resend cooldown rejects the second request.
        $payload['otp_token'] ??= $this->verifiedToken($payload['phone']);

        return $payload;
    }

    public function test_a_user_can_register_with_a_phone_and_password(): void
    {
        $response = $this->postJson('/api/auth/register', $this->payload());

        $response->assertCreated()
            ->assertJsonStructure(['token', 'user' => ['id', 'name', 'phone', 'roles', 'phone_verified']])
            ->assertJsonPath('user.roles', ['member'])
            ->assertJsonPath('user.phone_verified', true);

        $user = User::where('phone', '+994501234567')->first();

        $this->assertNotNull($user);
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertNotNull($user->phone_verified_at);
    }

    /** The whole point of the change: an account needs no email at all. */
    public function test_email_is_optional(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $this->assertNull(User::where('phone', '+994501234567')->first()->email);
    }

    /** Ops need full names: a first name alone is refused. */
    public function test_registration_needs_a_first_name_and_a_surname(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['name' => 'Aysel']))
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/auth/register', $this->payload(['name' => '  Aysel   ', 'phone' => '+994507654321']))
            ->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_an_email_can_still_be_given_at_registration(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['email' => 'member@example.com']))
            ->assertCreated();

        $this->assertDatabaseHas('users', [
            'phone' => '+994501234567',
            'email' => 'member@example.com',
        ]);
    }

    /** The wizard asks who the member is; the flags ride along on register. */
    public function test_registration_stores_the_role_flags(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['is_farmer' => true, 'is_seller' => true]))
            ->assertCreated()
            ->assertJsonPath('user.is_farmer', true)
            ->assertJsonPath('user.is_seller', true);

        $this->assertDatabaseHas('users', [
            'phone' => '+994501234567',
            'is_farmer' => true,
            'is_seller' => true,
        ]);
    }

    /** A member who picks neither role still gets a valid (both-false) account. */
    public function test_role_flags_default_to_false(): void
    {
        $this->postJson('/api/auth/register', $this->payload())
            ->assertCreated()
            ->assertJsonPath('user.is_farmer', false)
            ->assertJsonPath('user.is_seller', false)
            ->assertJsonPath('user.can_sell_goods', false);
    }

    public function test_registration_requires_a_verified_phone(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Test Member',
            'phone' => '+994501234567',
            'otp_token' => 'made-up-token',
            'password' => 'password',
            'password_confirmation' => 'password',
            'accept_terms' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('otp_token');

        $this->assertDatabaseMissing('users', ['phone' => '+994501234567']);
    }

    /** A token is proof for one number; it must not register a different one. */
    public function test_a_token_cannot_be_used_for_another_number(): void
    {
        $token = $this->verifiedToken('+994501234567');

        $this->postJson('/api/auth/register', [
            'name' => 'Test Member',
            'phone' => '+994557654321',
            'otp_token' => $token,
            'password' => 'password',
            'password_confirmation' => 'password',
            'accept_terms' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('otp_token');

        $this->assertDatabaseMissing('users', ['phone' => '+994557654321']);
    }

    public function test_a_token_cannot_be_spent_twice(): void
    {
        $token = $this->verifiedToken();

        $this->postJson('/api/auth/register', $this->payload(['otp_token' => $token]))->assertCreated();

        // Same proof, second account.
        $this->postJson('/api/auth/register', [
            'name' => 'Impostor',
            'phone' => '+994501234567',
            'otp_token' => $token,
            'password' => 'password',
            'password_confirmation' => 'password',
            'accept_terms' => true,
        ])->assertStatus(422);

        $this->assertSame(1, User::where('phone', '+994501234567')->count());
    }

    public function test_registration_rejects_a_non_azerbaijani_number(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Test Member',
            'phone' => '+905321234567',
            'otp_token' => 'irrelevant',
            'password' => 'password',
            'password_confirmation' => 'password',
            'accept_terms' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    public function test_registration_requires_accepting_the_terms(): void
    {
        $response = $this->postJson('/api/auth/register', $this->payload(['accept_terms' => false]));

        $response->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        $this->assertDatabaseMissing('users', ['phone' => '+994501234567']);
    }

    public function test_registration_stores_the_chosen_locale(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['locale' => 'ru']))->assertCreated();

        $this->assertDatabaseHas('users', ['phone' => '+994501234567', 'locale' => 'ru']);
    }

    public function test_registration_defaults_locale_to_azerbaijani(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $this->assertDatabaseHas('users', ['phone' => '+994501234567', 'locale' => 'az']);
    }

    /** However it was typed, one member is one row. */
    public function test_the_number_is_stored_canonically(): void
    {
        $token = $this->verifiedToken('+994501234567');

        $this->postJson('/api/auth/register', [
            'name' => 'Test Member',
            'phone' => '0501234567',
            'otp_token' => $token,
            'password' => 'password',
            'password_confirmation' => 'password',
            'accept_terms' => true,
        ])->assertCreated();

        $this->assertDatabaseHas('users', ['phone' => '+994501234567']);
    }

    public function test_login_returns_a_token_for_valid_credentials(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $this->postJson('/api/auth/login', [
            'phone' => '+994501234567',
            'password' => 'password',
        ])->assertOk()->assertJsonStructure(['token', 'user']);
    }

    public function test_login_accepts_the_number_in_any_local_shape(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        foreach (['+994501234567', '0501234567', '994501234567', '+994 50 123 45 67'] as $shape) {
            $this->postJson('/api/auth/login', ['phone' => $shape, 'password' => 'password'])
                ->assertOk();
        }
    }

    public function test_login_rejects_bad_credentials(): void
    {
        $this->postJson('/api/auth/login', [
            'phone' => '+994509999999',
            'password' => 'wrong',
        ])->assertStatus(422)->assertJsonValidationErrors('phone');
    }

    /**
     * A legacy row whose phone was stored non-canonically (a space in it) must
     * still log in: the lookup compares digit-only forms. This is the exact bug
     * that locked out a real account.
     */
    public function test_login_finds_a_legacy_non_normalized_phone(): void
    {
        $user = User::factory()->create(['phone' => '+994 103120665']);

        $this->postJson('/api/auth/login', [
            'phone' => '+994103120665',
            'password' => 'password',
        ])->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_email_login_is_gone(): void
    {
        $user = User::factory()->create(['email' => 'legacy@example.com']);

        $this->postJson('/api/auth/login', [
            'email' => 'legacy@example.com',
            'password' => 'password',
        ])->assertStatus(422)->assertJsonValidationErrors('phone');

        $this->assertNotNull($user->email);
    }

    /** The pre-check endpoint folded into otp/request, which is the real gate. */
    public function test_the_availability_endpoint_is_gone(): void
    {
        $this->postJson('/api/auth/check', ['email' => 'x@example.com'])->assertNotFound();
    }

    public function test_registering_consumes_the_verification_row(): void
    {
        $this->postJson('/api/auth/register', $this->payload())->assertCreated();

        $this->assertNotNull(
            PhoneVerification::where('phone', '+994501234567')->latest('id')->first()->consumed_at,
        );
    }

    /**
     * The designated test number (AUTH_TEST_PHONE) can register over and over,
     * with no SMS and a fixed code, so the signup flow can be exercised
     * repeatedly. Each new signup anonymizes the previous account on the number,
     * so exactly one live account ever holds it and login stays unambiguous.
     */
    public function test_the_designated_test_number_registers_repeatedly_without_sms(): void
    {
        config(['sms.test_phone' => '+994103120665']);
        $phone = '+994103120665';

        $signUp = function () use ($phone) {
            $this->postJson('/api/auth/otp/request', ['phone' => $phone, 'purpose' => 'register'])->assertOk();
            $token = $this->postJson('/api/auth/otp/verify', [
                'phone' => $phone, 'code' => '000000', 'purpose' => 'register',
            ])->assertOk()->json('token');

            return $this->postJson('/api/auth/register', [
                'name' => 'Repeat Tester', 'phone' => $phone, 'otp_token' => $token,
                'password' => 'password', 'password_confirmation' => 'password',
                'accept_terms' => true,
            ]);
        };

        $signUp()->assertCreated();
        // The uniqueness rule + resend cooldown would normally both block a
        // second immediate signup on the same number.
        $signUp()->assertCreated();

        // Never texted; exactly one live account holds the number (the first was
        // anonymized: phone nulled, deactivated).
        $this->assertSame(0, $this->sms->count());
        $this->assertSame(1, User::where('phone', $phone)->count());
        $this->assertSame(1, User::whereNull('phone')->where('is_active', false)->count());
    }

    public function test_the_test_number_setting_takes_a_list(): void
    {
        config(['sms.test_phone' => '+994103120665, 0500000001']);

        $this->assertTrue(AzPhone::isTestPhone('+994103120665'));
        $this->assertTrue(AzPhone::isTestPhone('050 000 00 01'));
        $this->assertFalse(AzPhone::isTestPhone('+994501234567'));

        config(['sms.test_phone' => null]);
        $this->assertFalse(AzPhone::isTestPhone('+994103120665'));
    }

    public function test_registration_takes_the_tractor_account_types(): void
    {
        // Owner and operator are chosen here and approved later by an admin.
        $this->postJson('/api/auth/register', $this->payload(['is_tractor_owner' => true, 'is_operator' => true]))
            ->assertCreated()
            ->assertJsonPath('user.is_tractor_owner', true)
            ->assertJsonPath('user.is_operator', true)
            ->assertJsonPath('user.owner_status', 'none')
            ->assertJsonPath('user.operator_status', 'none');
    }
}
