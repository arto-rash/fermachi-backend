<?php

namespace App\Enums;

enum UserRole: string
{
    case Farmer = 'farmer';
    case Owner = 'owner';
    case Operator = 'operator';
    case Admin = 'admin';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
