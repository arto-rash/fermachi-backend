<?php

namespace App\Enums;

enum TractorStatus: string
{
    case Available = 'available';
    case Busy = 'busy';
    case Maintenance = 'maintenance';
    case Inactive = 'inactive';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
