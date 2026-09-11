<?php

namespace App\Enums;

/**
 * What a lot is worth buying for. The three markets the platform serves
 * (see the heavy-equipment brief) want different things and pay differently,
 * so a lot declares which one it is in.
 */
enum LotGrade: string
{
    /** Working or semi-working: a farmer or a repair shop will run it. */
    case Reparable = 'reparable';
    /** A donor unit: bought by owners of the same model and parts dealers. */
    case Parts = 'parts';
    /** Beyond repair: bought by weight. */
    case Scrap = 'scrap';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
