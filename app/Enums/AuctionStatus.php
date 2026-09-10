<?php

namespace App\Enums;

/**
 * Lifecycle of one auction run. See FLOWS.md → "Hərrac (auctions)".
 *
 *  draft ──(listing approved)──► live | scheduled ──► live
 *  live ──(ends_at)──► unsold | sold | reserve_not_met ──► sold | unsold
 *  sold ──(order unpaid by the deadline)──► unpaid
 *  any open state ──► cancelled
 */
enum AuctionStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Live = 'live';
    case Sold = 'sold';
    case ReserveNotMet = 'reserve_not_met';
    case Unsold = 'unsold';
    case Cancelled = 'cancelled';
    case Unpaid = 'unpaid';

    /** Still occupying the listing: nothing else may run on it. */
    public function isActive(): bool
    {
        return in_array($this, [self::Draft, self::Scheduled, self::Live, self::ReserveNotMet, self::Sold], true);
    }

    /** Visible in the public catalogue (drafts await moderation). */
    public function isPublic(): bool
    {
        return $this !== self::Draft;
    }

    /** May be relisted from here. */
    public function isRelistable(): bool
    {
        return in_array($this, [self::Unsold, self::Unpaid, self::Cancelled], true);
    }

    /** The seller may still withdraw it (only while nobody has bid). */
    public function isOpen(): bool
    {
        return in_array($this, [self::Draft, self::Scheduled, self::Live], true);
    }

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
