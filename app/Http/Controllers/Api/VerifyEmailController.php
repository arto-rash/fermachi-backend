<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * @group Authentication
 *
 * Email confirmation. The link in the verification email hits `verify()` on the
 * API, which validates the signed URL, marks the address confirmed and bounces
 * the browser to the web app's /verify-email page. `resend()` re-sends the mail
 * for a signed-in but still-unverified member.
 */
class VerifyEmailController extends Controller
{
    /**
     * Confirm an email address from a signed link, then redirect to the web app.
     *
     * Not protected by the `signed`/`auth` middleware on purpose: the signature
     * is checked here so every outcome (ok / already / invalid) can redirect to
     * a friendly localized page instead of returning a bare 403.
     */
    public function verify(Request $request, string $id, string $hash): RedirectResponse
    {
        $front = rtrim((string) config('app.frontend_url'), '/');

        if (! $request->hasValidSignature()) {
            return redirect()->away("$front/verify-email?status=invalid");
        }

        $user = User::find($id);

        if (! $user || ! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return redirect()->away("$front/verify-email?status=invalid");
        }

        if ($user->hasVerifiedEmail()) {
            return redirect()->away("$front/verify-email?status=already");
        }

        $user->markEmailAsVerified();
        event(new Verified($user));

        return redirect()->away("$front/verify-email?status=success");
    }

    /**
     * Re-send the confirmation email to the authenticated, unverified member.
     */
    public function resend(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'already_verified'], 200);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['message' => 'sent'], 202);
    }
}
