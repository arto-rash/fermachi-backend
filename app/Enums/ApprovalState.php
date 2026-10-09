<?php

namespace App\Enums;

/**
 * Where an owner's or operator's application stands. Admins approve before the
 * account can send offers or accept invites.
 */
enum ApprovalState: string
{
    case None = 'none';
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
