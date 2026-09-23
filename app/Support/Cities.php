<?php

namespace App\Support;

/**
 * The places a listing can be in (config/cities.php): lookup by slug, a
 * localized name, and the nearest place to a coordinate.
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
