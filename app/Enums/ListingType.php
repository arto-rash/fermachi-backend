<?php

namespace App\Enums;

enum ListingType: string
{
    case Rental = 'rental';   // machinery/equipment hired out, optionally with an operator
    case Service = 'service'; // labor / expertise performed at a location
    case Goods = 'goods';     // physical inputs or produce sold by quantity

    /**
     * Whether listings of this type are tied to a geographic location
     * (and therefore participate in radius-based discovery).
     */
    public function requiresLocation(): bool
    {
        return $this !== self::Goods;
    }

    /**
     * Whether transactions of this type follow the scheduled-job lifecycle
     * (pending → accepted → in_progress → completed) rather than the
     * simpler goods-order flow.
     */
    public function isScheduled(): bool
    {
        return $this !== self::Goods;
    }

    /**
     * The transaction kind produced when this listing is purchased.
     */
    public function bookingKind(): BookingKind
    {
        return $this === self::Goods ? BookingKind::Order : BookingKind::Booking;
    }

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
