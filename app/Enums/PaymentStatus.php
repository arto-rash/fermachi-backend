<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Held = 'held';           // captured into escrow, not yet released to the payee
    case Completed = 'completed'; // released to the payee
    case Failed = 'failed';
    case Refunded = 'refunded';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
