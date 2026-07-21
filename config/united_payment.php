<?php

/*
|--------------------------------------------------------------------------
| United Payment (Azerbaijan) VPOS
|--------------------------------------------------------------------------
| The real card PSP behind Fermachi's escrow. Active only when
| PAYMENT_PROVIDER=united (otherwise the StubPaymentGateway runs and this is
| ignored, e.g. in tests). Point PAYMENT_BASE_URL at the production VPOS host
| when going live; it defaults to the test environment.
*/

return [
    'base_url' => env('PAYMENT_BASE_URL', 'https://test-vpos.unitedpayment.az/api'),

    // Login for POST /auth/ → JWT, sent as x-auth-token on every other call.
    'email' => env('PAYMENT_EMAIL'),
    'password' => env('PAYMENT_PASSWORD'),

    // Merchant id required on every transaction. memberId is the Fermachi user id.
    'partner_id' => env('PAYMENT_PARTNER_ID'),

    'timeout' => (int) env('PAYMENT_TIMEOUT', 30),

    // Language shown on the hosted checkout page (AZ | EN | RU).
    'language' => env('PAYMENT_LANGUAGE', 'AZ'),
];
