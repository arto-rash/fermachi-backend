<?php

namespace App\Enums;

enum UserRole: string
{
    case Member = 'member';     // base capability: any user can both buy and sell
    case Operator = 'operator'; // optional assignee who carries out rental/service jobs
    case Admin = 'admin';       // platform staff

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
