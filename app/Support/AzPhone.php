<?php

namespace App\Support;

/**
 * Azerbaijani mobile numbers, normalized and validated.
 *
 * Fermachi's identity is a phone number and its SMS only ever goes to an AZ
 * mobile, so both rules are stated once, here, and enforced at the edges:
 * validation on the way in (AzerbaijaniMobile rule) and SmsGateway on the way
 * out.
 *
 * AZ numbering is fixed and narrow – +994, a 2-digit operator prefix, then 7
 * digits – which a regex states exactly, so this deliberately avoids pulling in
 * libphonenumber's metadata. The clients keep using libphonenumber-js to
 * *format* as you type; the server owns what is *valid*.
 */
final class AzPhone
{
    /** National significant number length: 2-digit prefix + 7 digits. */
    private const NATIONAL_DIGITS = 9;

    /**
     * Canonicalize any shape a user or a legacy row might hold into E.164
     * (+994XXXXXXXXX), or null if it cannot be one.
     *
     * Accepts +994501234567, 994501234567, 0501234567 and 501234567, with any
     * spaces, dashes or parentheses. Note 0501234567 is 10 digits because of
     * the trunk 0, which is dropped in E.164.
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        $code = (string) config('sms.allowed_calling_code', '994');

        // 994XXXXXXXXX – already international (with or without a leading +).
        if (str_starts_with($digits, $code)) {
            $national = substr($digits, strlen($code));
        } elseif (str_starts_with($digits, '0')) {
            // 0XXXXXXXXX – national trunk form.
            $national = substr($digits, 1);
        } else {
            // XXXXXXXXX – bare national number.
            $national = $digits;
        }

        if (strlen($national) !== self::NATIONAL_DIGITS) {
            return null;
        }

        return '+'.$code.$national;
    }

    /**
     * Whether an E.164 string is an Azerbaijani *mobile*. Landlines are
     * rejected: an SMS to one is a paid unit that can never arrive.
     *
     * Pass output of normalize(); anything else is false by construction.
     */
    public static function isAzMobile(?string $e164): bool
    {
        if ($e164 === null) {
            return false;
        }

        $code = (string) config('sms.allowed_calling_code', '994');

        if (! preg_match('/^\+'.preg_quote($code, '/').'(\d{'.self::NATIONAL_DIGITS.'})$/', $e164, $m)) {
            return false;
        }

        $prefixes = (array) config('sms.allowed_mobile_prefixes', []);

        return in_array(substr($m[1], 0, 2), $prefixes, true);
    }

    /** normalize() + isAzMobile() in one step: the canonical form, or null. */
    public static function toAzMobile(?string $raw): ?string
    {
        $e164 = self::normalize($raw);

        return self::isAzMobile($e164) ? $e164 : null;
    }

    /** The msisdn shape ATL wants on the wire: E.164 without the plus. */
    public static function toMsisdn(string $e164): string
    {
        return ltrim($e164, '+');
    }

    /**
     * Whether this number is a designated test number (env AUTH_TEST_PHONE, a
     * comma-separated list), used to register repeatedly without SMS. False
     * unless the env var is set. Compares in canonical E.164.
     */
    public static function isTestPhone(?string $raw): bool
    {
        $normalized = self::normalize($raw);
        if ($normalized === null) {
            return false;
        }

        foreach (explode(',', (string) config('sms.test_phone')) as $test) {
            if (self::normalize($test) === $normalized) {
                return true;
            }
        }

        return false;
    }
}
