<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function verifyUrl(User $user): string
    {
        return URL::temporarySignedRoute(
            'verification.verify',
            Carbon::now()->addHour(),
            ['id' => $user->id, 'hash' => sha1($user->email)],
        );
    }

    public function test_a_valid_link_confirms_the_email_and_redirects(): void
    {
        $user = User::factory()->unverified()->create();

        $response = $this->get($this->verifyUrl($user));

        $response->assertRedirect(config('app.frontend_url').'/verify-email?status=success');
        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_a_tampered_link_does_not_confirm_the_email(): void
    {
        $user = User::factory()->unverified()->create();

        $tampered = str_replace(sha1($user->email), sha1('someone-else@example.com'), $this->verifyUrl($user));
        $response = $this->get($tampered);

        $response->assertRedirect(config('app.frontend_url').'/verify-email?status=invalid');
        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_an_already_verified_link_reports_already(): void
    {
        $user = User::factory()->create(); // factory verifies by default

        $response = $this->get($this->verifyUrl($user));

        $response->assertRedirect(config('app.frontend_url').'/verify-email?status=already');
    }

    public function test_resend_requires_authentication(): void
    {
        $this->postJson('/api/auth/email/resend')->assertUnauthorized();
    }

    public function test_resend_sends_the_email_for_an_unverified_member(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/auth/email/resend')->assertStatus(202);

        Notification::assertSentTo($user, VerifyEmailNotification::class);
    }

    public function test_resend_is_a_noop_for_a_verified_member(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/auth/email/resend')
            ->assertOk()
            ->assertJsonPath('message', 'already_verified');

        Notification::assertNothingSent();
    }
}
