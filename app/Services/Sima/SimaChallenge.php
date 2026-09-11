<?php

namespace App\Services\Sima;

use Illuminate\Support\Carbon;

/** A pending SIMA confirmation: what the client shows and polls on. */
final class SimaChallenge
{
    public function __construct(
        public readonly string $reference,
        public readonly Carbon $expiresAt,
        /** Deep link into the SIMA app (null when the provider only returns a code). */
        public readonly ?string $deepLink = null,
        /** Short code the member checks against what their SIMA app displays. */
        public readonly ?string $code = null,
    ) {}
}
