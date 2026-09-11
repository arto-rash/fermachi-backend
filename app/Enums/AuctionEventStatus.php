<?php

namespace App\Enums;

/**
 * A sale's own lifecycle, separate from the lots in it.
 *
 *  draft      – being assembled, not public
 *  scheduled  – published; the countdown runs and its lots take advance bids
 *  live       – the sale day; lots are closing
 *  closed     – every lot has fallen
 */
enum AuctionEventStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Live = 'live';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    /** Visible to the public (a draft is still being put together). */
    public function isPublic(): bool
    {
        return $this !== self::Draft;
    }

    /** Still taking bids. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Scheduled, self::Live], true);
    }

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
