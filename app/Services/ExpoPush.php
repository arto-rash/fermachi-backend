<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends background push notifications to a user's devices via the Expo Push
 * service (https://docs.expo.dev/push-notifications/sending-notifications/).
 *
 * Expo push tokens look like `ExponentPushToken[xxxxxxxx]`. Other stored tokens
 * (e.g. raw FCM/web) are ignored here. Invalid tokens are pruned when Expo
 * reports `DeviceNotRegistered`.
 */
class ExpoPush
{
    private const ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    /**
     * @param  array<string, mixed>  $data  arbitrary payload (e.g. booking_id) for deep-linking
     */
    public function send(User $user, string $title, string $body, array $data = []): void
    {
        $tokens = $user->deviceTokens()
            ->where('token', 'like', 'ExponentPushToken[%')
            ->pluck('token')
            ->all();

        if (empty($tokens)) {
            return;
        }

        $messages = array_map(fn (string $to) => [
            'to' => $to,
            'sound' => 'default',
            'title' => $title,
            'body' => $body,
            'data' => $data,
            'channelId' => 'default',
            'priority' => 'high',
        ], $tokens);

        try {
            $response = Http::acceptJson()
                ->timeout(8)
                ->post(self::ENDPOINT, $messages);

            $this->pruneInvalidTokens($tokens, $response->json('data') ?? []);
        } catch (\Throwable $e) {
            // Never let a push failure break the request that triggered it.
            Log::warning('Expo push failed: '.$e->getMessage());
        }
    }

    /**
     * @param  array<int, string>  $tokens
     * @param  array<int, array<string, mixed>>  $receipts
     */
    private function pruneInvalidTokens(array $tokens, array $receipts): void
    {
        foreach ($receipts as $i => $receipt) {
            if (($receipt['status'] ?? null) === 'error'
                && ($receipt['details']['error'] ?? null) === 'DeviceNotRegistered'
                && isset($tokens[$i])) {
                DeviceToken::where('token', $tokens[$i])->delete();
            }
        }
    }
}
