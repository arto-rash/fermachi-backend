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

    'paths' => ['api/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_filter(
        explode(',', (string) env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000'))
    ),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
