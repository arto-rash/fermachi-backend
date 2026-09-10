<?php

namespace App\Enums;

/**
 * A history row is either a placement by a bidder or the proxy engine
 * answering on a leader's behalf (up to their hidden maximum).
 */
enum BidKind: string
{
    case Bid = 'bid';
    case Auto = 'auto';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
