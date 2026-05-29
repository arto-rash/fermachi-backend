<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case MobileMoney = 'mobile_money';
    case Card = 'card';
    case BankTransfer = 'bank_transfer';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
