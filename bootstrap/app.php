<?php

use App\Http\Middleware\EnsurePhoneIsVerified;
use App\Http\Middleware\SetLocale;
use App\Services\Auction\AuctionRejected;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Both clients authenticate with Sanctum bearer tokens, so the channel-auth
    // endpoint (/broadcasting/auth) must use the sanctum guard, not web sessions.
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        attributes: ['middleware' => ['auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Localize API responses (login/validation errors) from the X-Locale header.
        $middleware->api(append: [SetLocale::class]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            // Gates transactional endpoints behind a confirmed phone number.
            'verified' => EnsurePhoneIsVerified::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // A refused bid/seller action: 422 with a machine-readable `code` (and
        // e.g. `min_next_bid`) so the clients re-render instead of alerting.
        $exceptions->render(fn (AuctionRejected $e) => response()->json($e->toPayload(), 422));
    })->create();
