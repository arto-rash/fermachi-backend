<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | Origins allowed to call the API from a browser are driven by the
    | CORS_ALLOWED_ORIGINS env var (comma-separated). Mobile / native clients
    | are not subject to CORS and do not need to be listed.
    |
    | Using token (Bearer) auth, so credentials (cookies) are NOT sent and
    | 'supports_credentials' stays false.
    |
    */

    // 'broadcasting/auth' is the Echo private-channel authorizer, called by the
    // browser from the web app's origin — it must be CORS-allowed too.
    'paths' => ['api/*', 'broadcasting/auth'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_filter(
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000'))
    ),

    // Any localhost / 127.0.0.1 dev port (Expo web :8081/:19006, Vite, Next dev, …).
    // Safe here because the API is Bearer-token only (no cookies / credentials).
    'allowed_origins_patterns' => [
        '#^https?://localhost(:\d+)?$#',
        '#^https?://127\.0\.0\.1(:\d+)?$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
