<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Background push to the Flutter app through Firebase Cloud Messaging
 * (HTTP v1): FCM on Android, APNs via FCM on iOS.
 *
 * Sends to every stored token that is NOT an Expo token (those go through
 * ExpoPush), so both apps are served while the RN app is still in use.
 * Authenticates with a service account: a short-lived OAuth token is minted
 * from a self-signed JWT and cached, so no Google SDK is needed.
 */
class FcmPush
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /**
     * @param  array<string, mixed>  $data  deep-link payload (type, booking_id, …)
     */
    public function send(User $user, string $title, string $body, array $data = []): void
    {
        $account = $this->serviceAccount();
        if ($account === null) {
            return;
        }

        $tokens = $user->deviceTokens()
            ->where('token', 'not like', 'ExponentPushToken[%')
            ->pluck('token')
            ->all();

        if (empty($tokens)) {
            return;
        }

        try {
            $access = $this->accessToken($account);
        } catch (\Throwable $e) {
            Log::warning('FCM auth failed: '.$e->getMessage());

            return;
        }

        $project = config('services.fcm.project_id') ?: $account['project_id'];
        $url = "https://fcm.googleapis.com/v1/projects/{$project}/messages:send";
        // FCM data values must all be strings; nulls are dropped.
        $payload = array_map('strval', array_filter($data, fn ($v) => $v !== null));

        foreach ($tokens as $token) {
            try {
                $response = Http::withToken($access)->acceptJson()->timeout(8)->post($url, [
                    'message' => [
                        'token' => $token,
                        'notification' => ['title' => $title, 'body' => $body],
                        'data' => (object) $payload,
                        'android' => [
                            'priority' => 'high',
                            'notification' => ['channel_id' => 'default', 'sound' => 'default'],
                        ],
                        'apns' => ['payload' => ['aps' => ['sound' => 'default']]],
                    ],
                ]);

                if ($this->isDeadToken($response->status(), $response->json('error.details') ?? [])) {
                    DeviceToken::where('token', $token)->delete();
                }
            } catch (\Throwable $e) {
                // Never let a push failure break the request that triggered it.
                Log::warning('FCM push failed: '.$e->getMessage());
            }
        }
    }

    /** @param array<int, array<string, mixed>> $details */
    private function isDeadToken(int $status, array $details): bool
    {
        if ($status === 404) {
            return true; // UNREGISTERED: the app was removed or the token rotated
        }
        foreach ($details as $d) {
            if (($d['errorCode'] ?? null) === 'UNREGISTERED') {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string>|null */
    private function serviceAccount(): ?array
    {
        $raw = config('services.fcm.credentials');
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        if (! str_starts_with(ltrim($raw), '{') && is_file($raw)) {
            $raw = (string) file_get_contents($raw);
        }
        $json = json_decode($raw, true);

        return is_array($json) && isset($json['client_email'], $json['private_key'], $json['project_id']) ? $json : null;
    }

    /** @param array<string, string> $account */
    private function accessToken(array $account): string
    {
        return Cache::remember('fcm:access-token:'.md5($account['client_email']), now()->addMinutes(50), function () use ($account) {
            $now = time();
            $segments = [
                $this->b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
                $this->b64(json_encode([
                    'iss' => $account['client_email'],
                    'scope' => self::SCOPE,
                    'aud' => self::TOKEN_URL,
                    'iat' => $now,
                    'exp' => $now + 3600,
                ])),
            ];
            $signature = '';
            if (! openssl_sign(implode('.', $segments), $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('Could not sign the FCM service-account JWT.');
            }
            $jwt = implode('.', [...$segments, $this->b64($signature)]);

            $response = Http::asForm()->timeout(8)->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ])->throw();

            return (string) $response->json('access_token');
        });
    }

    private function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
