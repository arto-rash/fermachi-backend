<?php

namespace App\Support;

/**
 * Keeps SMS text inside the GSM-7 alphabet, which is purely a cost decision.
 *
 * A GSM-7 message fits 160 characters per paid segment. A single character
 * outside the alphabet – ə, ğ, ı, ş and friends – forces the whole message to
 * UCS-2, which fits only 70. So one Azerbaijani diacritic can double the bill
 * for every SMS the platform sends.
 *
 * Fermachi therefore writes its SMS copy in plain ASCII ("tesdiq kodu", not
 * "təsdiq kodu"). This class transliterates anything that slips through and
 * SmsGateway refuses to send what it cannot reduce, so the rule cannot be
 * broken by accident later.
 */
final class SmsText
{
    /**
     * Azerbaijani first, then the Turkish/Latin neighbours that turn up in
     * pasted copy. ö/ü technically exist in GSM-7, but they are transliterated
     * too so the rule stays one rule: SMS text is ASCII.
     */
    private const TRANSLITERATIONS = [
        // Azerbaijani
        'ə' => 'e', 'Ə' => 'E',
        'ö' => 'o', 'Ö' => 'O',
        'ğ' => 'g', 'Ğ' => 'G',
        'ç' => 'c', 'Ç' => 'C',
        'ş' => 's', 'Ş' => 'S',
        'ü' => 'u', 'Ü' => 'U',
        'ı' => 'i', 'İ' => 'I',
        // Neighbours / stray Latin
        'â' => 'a', 'Â' => 'A',
        'ä' => 'a', 'Ä' => 'A',
        'é' => 'e', 'É' => 'E',
        'è' => 'e', 'È' => 'E',
        'î' => 'i', 'Î' => 'I',
        'ô' => 'o', 'Ô' => 'O',
        'û' => 'u', 'Û' => 'U',
        'ñ' => 'n', 'Ñ' => 'N',
        // Punctuation that sneaks in from editors and would break the alphabet.
        '–' => '-', '—' => '-', '‑' => '-',
        '“' => '"', '”' => '"', '„' => '"',
        '‘' => "'", '’' => "'",
        '…' => '...',
        ' ' => ' ', // non-breaking space
    ];

    /**
     * Reduce text to ASCII. Does not guarantee success – text with no ASCII
     * equivalent (Cyrillic, say) survives unchanged, and isAscii() will then
     * report false rather than let a silently mangled or double-priced message
     * go out.
     */
    public static function toAscii(string $text): string
    {
        return strtr($text, self::TRANSLITERATIONS);
    }

    /**
     * Printable ASCII only (plus CR/LF). Every character here is a single
     * GSM-7 septet, so 160 of them cost one unit.
     */
    public static function isAscii(string $text): bool
    {
        return (bool) preg_match('/^[\x20-\x7E\r\n]*$/', $text);
    }

    /** The characters that would force UCS-2, for a useful exception message. */
    public static function offendingCharacters(string $text): array
    {
        preg_match_all('/[^\x20-\x7E\r\n]/u', $text, $m);

        return array_values(array_unique($m[0] ?? []));
    }
}
