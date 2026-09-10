<?php

namespace App\Enums;

/**
 * How a listing is sold: at its listed price, or to the highest bidder in a
 * timed auction (Hərrac). Auction lots carry their state in App\Models\Auction.
 */
enum SaleMode: string
{
    case Fixed = 'fixed';
    case Auction = 'auction';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
