<?php

namespace App\Services\Sima;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Development stand-in for SIMA. It issues a challenge and accepts it back,
 * so the whole gate (the prompt, the wait, the verified badge, the bid that
 * was blocked and now goes through) can be built and demonstrated before the
 * provider agreement exists. It proves nothing: never enable it in production.
 */
class StubSimaVerifier implements SimaVerifier
{
    private const TTL_SECONDS = 300;

    public function start(User $user): SimaChallenge
    {
        $reference = 'sima_'.Str::random(24);
        $code = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);

        Cache::put($this->key($user, $reference), $code, self::TTL_SECONDS);

        return new SimaChallenge(
            reference: $reference,
            expiresAt: now()->addSeconds(self::TTL_SECONDS),
            deepLink: null,
            code: $code,
        );
    }

    public function confirm(User $user, string $reference): SimaIdentity
    {
        if (! Cache::pull($this->key($user, $reference))) {
            throw new SimaException(__('messages.sima_failed'));
        }

        // The real provider returns the name on the certificate; the member's
        // own name is the closest honest stand-in.
        return new SimaIdentity(reference: $reference, name: $user->name);
    }

    private function key(User $user, string $reference): string
    {
        return "sima:{$user->id}:{$reference}";
    }
}
