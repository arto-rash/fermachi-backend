<?php

namespace Tests\Feature;

use App\Models\DeviceToken;
use App\Models\User;
use App\Services\FcmPush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Push to the mobile app through FCM HTTP v1; leftover Expo tokens are skipped. */
class FcmPushTest extends TestCase
{
    use RefreshDatabase;

    private function configureServiceAccount(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        config()->set('services.fcm.credentials', json_encode([
            'type' => 'service_account',
            'project_id' => 'fermachi-test',
            'client_email' => 'push@fermachi-test.iam.gserviceaccount.com',
            'private_key' => $pem,
        ]));
    }

    private function fakeGoogle(int $sendStatus = 200, array $sendBody = ['name' => 'projects/x/messages/1']): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response($sendBody, $sendStatus),
        ]);
    }

    public function test_it_sends_to_fcm_tokens_only(): void
    {
        $this->configureServiceAccount();
        $this->fakeGoogle();
        $user = User::factory()->create();
        DeviceToken::create(['user_id' => $user->id, 'token' => 'fcm-token-abc', 'platform' => 'android']);
        DeviceToken::create(['user_id' => $user->id, 'token' => 'ExponentPushToken[xyz]', 'platform' => 'ios']);

        app(FcmPush::class)->send($user, 'Title', 'Body', ['booking_id' => 7, 'type' => null]);

        Http::assertSentCount(2); // token exchange + one message
        Http::assertSent(function ($request) {
            if (! str_contains($request->url(), 'fcm.googleapis.com')) {
                return false;
            }
            $m = $request['message'];

            return str_contains($request->url(), '/projects/fermachi-test/messages:send')
                && $request->hasHeader('Authorization', 'Bearer ya29.test')
                && $m['token'] === 'fcm-token-abc'
                && $m['notification']['title'] === 'Title'
                && (array) $m['data'] === ['booking_id' => '7'];
        });
    }

    public function test_an_unregistered_token_is_pruned(): void
    {
        $this->configureServiceAccount();
        $this->fakeGoogle(404, ['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]]);
        $user = User::factory()->create();
        DeviceToken::create(['user_id' => $user->id, 'token' => 'stale-token', 'platform' => 'android']);

        app(FcmPush::class)->send($user, 'Title', 'Body');

        $this->assertDatabaseMissing('device_tokens', ['token' => 'stale-token']);
    }

    public function test_it_is_a_no_op_without_credentials(): void
    {
        config()->set('services.fcm.credentials', null);
        Http::fake();
        $user = User::factory()->create();
        DeviceToken::create(['user_id' => $user->id, 'token' => 'fcm-token-abc', 'platform' => 'android']);

        app(FcmPush::class)->send($user, 'Title', 'Body');

        Http::assertNothingSent();
    }
}
