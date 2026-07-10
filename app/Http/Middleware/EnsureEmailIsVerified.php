<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates money/trust actions (place order, sell, pay, claim) behind a confirmed
 * email. A member can log in and browse unverified; these endpoints return a
 * 403 with a machine-readable `code` so the clients can show a "confirm your
 * email" prompt with a resend button. Enforcement lives here, not on the client.
 */
class EnsureEmailIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            $locale = in_array($user->locale, ['az', 'en', 'ru'], true)
                ? $user->locale
                : (string) config('app.fallback_locale', 'en');

            return response()->json([
                'message' => __('messages.email_unverified', [], $locale),
                'code' => 'email_unverified',
            ], 403);
        }

        return $next($request);
    }
}
