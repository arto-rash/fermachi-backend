<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Services\Sima\SimaException;
use App\Services\Sima\SimaVerifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Auth: SIMA
 *
 * Identity verification with SIMA, Azerbaijan's mobile e-signature. Signing
 * up and browsing need only a phone; bidding at auction needs this. Two steps
 * because the confirmation happens in the member's SIMA app, not here.
 */
class SimaController extends Controller
{
    public function __construct(protected SimaVerifier $sima) {}

    /** Open a challenge for the member to confirm in their SIMA app. */
    public function start(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasSimaIdentity()) {
            return response()->json(['message' => __('messages.sima_already'), 'verified' => true]);
        }

        $challenge = $this->sima->start($user);

        return response()->json([
            'reference' => $challenge->reference,
            'expires_at' => $challenge->expiresAt->toIso8601String(),
            'deep_link' => $challenge->deepLink,
            // Shown next to the prompt so the member can check it matches
            // what their SIMA app displays before confirming.
            'code' => $challenge->code,
        ]);
    }

    /** Collect the signed result and mark the member verified. */
    public function confirm(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:128']]);
        $user = $request->user();

        if ($user->hasSimaIdentity()) {
            return UserResource::make($user)->response();
        }

        try {
            $identity = $this->sima->confirm($user, $data['reference']);
        } catch (SimaException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'sima_failed'], 422);
        }

        $user->forceFill([
            'sima_verified_at' => now(),
            'sima_ref' => $identity->reference,
            'sima_name' => $identity->name,
        ])->save();

        return UserResource::make($user->refresh())->response();
    }
}
