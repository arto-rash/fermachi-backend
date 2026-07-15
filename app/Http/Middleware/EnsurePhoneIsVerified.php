<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gates money/trust actions (place order, sell, pay, claim) behind a confirmed
 * phone number. Returns a 403 with a machine-readable `code` so the clients can
 * prompt rather than show a raw error. Enforcement lives here, not on the client.
 *
 * Under the phone-first flow every account is verified the moment it exists, so
 * in practice this only ever catches legacy rows that never had a number on
 * file. It stays because the guarantee should be enforced, not assumed.
 */
class EnsurePhoneIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && ! $user->hasVerifiedPhone()) {
            $locale = in_array($user->locale, ['az', 'en', 'ru'], true)
                ? $user->locale
                : (string) config('app.fallback_locale', 'en');

            return response()->json([
                'message' => __('messages.phone_unverified', [], $locale),
                'code' => 'phone_unverified',
            ], 403);
        }

        return $next($request);
    }
}
