<?php

namespace App\Support;

/**
 * Azerbaijan's cities and districts (config/cities.php): lookup by slug, a
 * localized name, and the nearest place to a coordinate. A listing's city, a
 * member's and a farm's region are all one of these slugs.
 */
class Cities
{
    /** How far from a town centre a coordinate may be and still be "in" it. */
    public const NEAREST_MAX_KM = 60;

    /** @return array<string, array{az: string, en: string, ru: string, lat: float, lng: float}> */
    public static function all(): array
    {
        return (array) config('cities', []);
    }

    /** @return list<string> */
    public static function slugs(): array
    {
        return array_keys(self::all());
    }

    /** @return array{az: string, en: string, ru: string, lat: float, lng: float}|null */
    public static function find(?string $slug): ?array
    {
        return $slug !== null ? (self::all()[$slug] ?? null) : null;
    }

    /** @return array{0: float, 1: float}|null the place's centre as [lat, lng] */
    public static function center(?string $slug): ?array
    {
        $city = self::find($slug);

        return $city !== null ? [(float) $city['lat'], (float) $city['lng']] : null;
    }

    public static function name(?string $slug, ?string $locale = null): ?string
    {
        $city = self::find($slug);
        if ($city === null) {
            return null;
        }
        $locale ??= app()->getLocale();

        return $city[$locale] ?? $city['az'];
    }

    /**
     * The place whose centre is closest to the point, or null when even the
     * closest is further than $maxKm (a point abroad, or a bad fix).
     */
    public static function nearest(float $lat, float $lng, float $maxKm = self::NEAREST_MAX_KM): ?string
    {
        $best = null;
        $bestKm = INF;
        foreach (self::all() as $slug => $city) {
            $km = self::distanceKm($lat, $lng, (float) $city['lat'], (float) $city['lng']);
            if ($km < $bestKm) {
                $best = $slug;
                $bestKm = $km;
            }
        }

        return $bestKm <= $maxKm ? $best : null;
    }

    /**
     * The region slug for whatever a client sent: a slug as is; free text
     * ("Lənkəran rayonu", "Lankaran District", "Ленкорань") by a place name
     * in it; else the place nearest the point. Null when none fits. Older app
     * builds send free text, so they keep working.
     */
    public static function resolve(?string $raw, mixed $lat = null, mixed $lng = null): ?string
    {
        $raw = trim((string) $raw);
        if ($raw !== '' && self::find($raw) !== null) {
            return $raw;
        }
        if ($raw !== '') {
            $text = ' '.self::fold($raw).' ';
            $best = null;
            $bestLen = 0;
            foreach (self::all() as $slug => $city) {
                foreach (['az', 'en', 'ru'] as $l) {
                    $name = self::fold($city[$l]);
                    if (mb_strlen($name) > $bestLen && preg_match('/(^|[^\p{L}])'.preg_quote($name, '/').'([^\p{L}]|$)/u', $text)) {
                        $best = $slug;
                        $bestLen = mb_strlen($name);
                    }
                }
            }
            if ($best !== null) {
                return $best;
            }
        }
        if (is_numeric($lat) && is_numeric($lng)) {
            return self::nearest((float) $lat, (float) $lng);
        }

        return null;
    }

    /** Lower case without accents, ə→e and ı→i, for matching names. */
    private static function fold(string $s): string
    {
        $s = mb_strtolower(str_replace(['I', 'İ'], ['ı', 'i'], $s));
        $s = str_replace(['ə', 'ı', 'ё'], ['e', 'i', 'е'], $s);
        $s = \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s;

        return (string) preg_replace('/\p{Mn}/u', '', $s);
    }

    /**
     * Sort key in Azerbaijani alphabetical order (A B C Ç D E Ə F G Ğ H X I
     * İ J K Q L M N O Ö P R S Ş T U Ü V Y Z), which neither byte order nor
     * the server's collation gets right.
     */
    public static function azSortKey(string $name): string
    {
        $alphabet = ['a', 'b', 'c', 'ç', 'd', 'e', 'ə', 'f', 'g', 'ğ', 'h', 'x', 'ı', 'i', 'j', 'k', 'q', 'l', 'm', 'n', 'o', 'ö', 'p', 'r', 's', 'ş', 't', 'u', 'ü', 'v', 'y', 'z'];
        $rank = array_flip($alphabet);
        $lower = mb_strtolower(str_replace('I', 'ı', $name));
        $key = '';
        foreach (mb_str_split($lower) as $ch) {
            $key .= isset($rank[$ch]) ? chr(65 + $rank[$ch]) : $ch;
        }

        return $key;
    }

    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
