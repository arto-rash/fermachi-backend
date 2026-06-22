<?php

namespace App\Enums;

enum Locale: string
{
    case Azerbaijani = 'az'; // source/default locale
    case English = 'en';
    case Russian = 'ru';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
