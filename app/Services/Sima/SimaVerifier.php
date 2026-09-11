<?php

namespace App\Services\Sima;

use App\Models\User;

/**
 * SIMA (Sadələşdirilmiş İmza), Azerbaijan's mobile e-signature, used here as
 * an identity check rather than a login: the member already signs in with a
 * phone, and this proves a legally recognised person stands behind a bid.
 *
 * Two steps, because the real flow is out-of-band: `start` asks SIMA for a
 * challenge the member confirms in their SIMA app, `confirm` collects the
 * signed result. Swapping the stub for the live provider is a config change.
 */
interface SimaVerifier
{
    /** Open a challenge the member confirms in the SIMA app. */
    public function start(User $user): SimaChallenge;

    /**
     * Collect the signed result for a challenge.
     *
     * @throws SimaException when the member declined it or it expired
     */
    public function confirm(User $user, string $reference): SimaIdentity;
}
