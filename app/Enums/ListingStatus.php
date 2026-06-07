<?php

namespace App\Enums;

enum ListingStatus: string
{
    case Available = 'available';
    case Busy = 'busy';
    case Maintenance = 'maintenance';
    case Inactive = 'inactive';
    case OutOfStock = 'out_of_stock'; // goods with no remaining quantity

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
