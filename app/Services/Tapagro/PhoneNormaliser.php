<?php

namespace App\Services\Tapagro;

/**
 * Turns the partner's phone strings into dialable E.164 numbers.
 *
 * Their field is free text and arrives in several shapes, all Azerbaijani:
 *
 *   "508282828"   9 digits, operator code first        -> +994508282828
 *   "0553603269"  10 digits with the trunk 0           -> +994553603269
 *   "124503417"   9 digits, Baku landline (12)         -> +994124503417
 *   "+994 50 ..."  already international                -> +994...
 *
 * Anything that cannot be resolved to a plausible number is kept as-is and
 * marked undialable, so the UI can show it as text rather than a dead tel:
 * link. Some rows hold four-digit short codes and other junk.
 */
class PhoneNormaliser
{
    private const COUNTRY = '994';

    /**
     * Split a free-text field into individual numbers and normalise each.
     *
     * @return array<int, array{raw: string, e164: ?string}>
     */
    public static function parse(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        // Sellers occasionally list several numbers in the one field.
        $candidates = preg_split('/[,;\/\n]+| и | və /iu', $value) ?: [];

        $out = [];
        foreach ($candidates as $candidate) {
            $raw = trim($candidate);
            if ($raw === '') {
                continue;
            }
            $out[] = ['raw' => $raw, 'e164' => self::e164($raw)];
        }

        // Same number written two ways is still one number.
        $seen = [];
        return array_values(array_filter($out, function (array $p) use (&$seen) {
            $key = $p['e164'] ?? mb_strtolower($p['raw']);
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;

            return true;
        }));
    }

    /** The dialable form, or null when the digits can't be a real number here. */
    public static function e164(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if ($digits === '') {
            return null;
        }

        // Already international.
        if (str_starts_with($digits, self::COUNTRY) && strlen($digits) === 12) {
            return '+'.$digits;
        }

        // Trunk prefix: 0XX XXX XX XX.
        if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
            return '+'.self::COUNTRY.substr($digits, 1);
        }

        // Bare national number: XX XXX XX XX.
        if (strlen($digits) === 9) {
            return '+'.self::COUNTRY.$digits;
        }

        // Short codes and typos: keep the text, drop the link.
        return null;
    }
}
