<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Driver
    |--------------------------------------------------------------------------
    |
    | atl   – the real ATL InfoTech gateway (production).
    | log   – writes the message to the Laravel log and sends nothing. The
    |         default, so local development never spends a unit and the OTP
    |         stays readable in storage/logs/laravel.log.
    | array – records sends in memory for the test suite.
    |
    */

    'driver' => env('SMS_DRIVER', 'log'),

    /*
    |--------------------------------------------------------------------------
    | Test phone
    |--------------------------------------------------------------------------
    |
    | AZ mobiles designated for repeated registration testing, comma-separated
    | (e.g. "+994103120665,+994500000001"). When set, each number: skips the SMS send and OTP rate limits, always verifies with
    | `test_code`, bypasses the phone-uniqueness rule, and has any prior account
    | anonymized on re-register (so login stays unambiguous). Leave UNSET in real
    | production — anyone who knows the number could register it without owning it.
    |
    */

    'test_phone' => env('AUTH_TEST_PHONE'),
    'test_code' => env('AUTH_TEST_CODE', '000000'),

    /*
    |--------------------------------------------------------------------------
    | ATL InfoTech
    |--------------------------------------------------------------------------
    |
    | The JSON API (index.php?app=json_api_send). `key` on the wire is
    | md5(password), computed in AtlSmsDriver – store the raw password here.
    | `sender` must be one of the names ATL approved for the account:
    | Fermachi, Fermachi.az, Fermachi AI.
    |
    */

    'atl' => [
        'endpoint' => env('SMS_ATL_ENDPOINT', 'https://click.atlsms.az/index.php'),
        'login' => env('SMS_ATL_LOGIN'),
        'password' => env('SMS_ATL_PASSWORD'),
        'sender' => env('SMS_ATL_SENDER', 'Fermachi'),
        'timeout' => (int) env('SMS_ATL_TIMEOUT', 8),
    ],

    /*
    |--------------------------------------------------------------------------
    | Recipient allowlist
    |--------------------------------------------------------------------------
    |
    | Fermachi only ever texts Azerbaijani mobiles. SmsGateway refuses anything
    | else before a driver is ever reached, so a bad number costs nothing and
    | can never leave the country. Prefixes are the 2-digit national operator
    | codes: 10/50/51 Azercell, 55/99 Bakcell, 70/77 Nar, 60 Naxtel. Landlines
    | (12 = Baku) are deliberately absent – an SMS to them is wasted money.
    |
    */

    'allowed_calling_code' => '994',

    'allowed_mobile_prefixes' => ['10', '50', '51', '55', '60', '70', '77', '99'],

    /*
    |--------------------------------------------------------------------------
    | One-time codes
    |--------------------------------------------------------------------------
    |
    | Every limit here is a cost control as much as an anti-abuse control: one
    | SMS is one paid unit, so a code is only ever sent to a free (register) or
    | known (password reset) Azerbaijani mobile, and never faster than the
    | cooldown.
    |
    */

    'otp' => [
        'length' => 6,
        // Seconds a code stays valid.
        'ttl' => 300,
        // Seconds before a resend is allowed.
        'resend_cooldown' => 60,
        'max_sends_per_hour' => 3,
        'max_sends_per_day' => 5,
        // Wrong guesses before the code is burned.
        'max_attempts' => 5,
        // Seconds the post-verify token stays usable at register/reset.
        'token_ttl' => 900,
    ],

];
