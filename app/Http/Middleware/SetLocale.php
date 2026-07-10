<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the app locale from the client's `X-Locale` header (az/en/ru) so API
 * responses — including login/validation messages, where no authenticated user
 * exists yet — come back in the caller's language. Falls back to the app default.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->header('X-Locale');

        if (in_array($locale, ['az', 'en', 'ru'], true)) {
            app()->setLocale($locale);
        }

        return $next($request);
    }
}
