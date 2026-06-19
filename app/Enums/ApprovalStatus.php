<?php

namespace App\Enums;

/**
 * Moderation state of a listing. New (and edited) listings are `pending` and
 * hidden from public discovery until an admin `approved` them; `rejected` carries
 * a reason back to the seller. Separate from ListingStatus (availability).
 */
enum ApprovalStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
