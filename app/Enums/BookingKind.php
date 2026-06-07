<?php

namespace App\Enums;

enum BookingKind: string
{
    case Booking = 'booking'; // scheduled job (rental/service): pending → accepted → in_progress → completed
    case Order = 'order';     // goods purchase: pending → accepted → completed (no scheduling/operator)

    /**
     * Booking statuses that are valid for this kind. Orders skip the
     * scheduling / in-progress steps used by scheduled jobs.
     *
     * @return list<BookingStatus>
     */
    public function statuses(): array
    {
        return match ($this) {
            self::Booking => [
                BookingStatus::Pending,
                BookingStatus::Accepted,
                BookingStatus::Declined,
                BookingStatus::Scheduled,
                BookingStatus::InProgress,
                BookingStatus::Completed,
                BookingStatus::Cancelled,
            ],
            self::Order => [
                BookingStatus::Pending,
                BookingStatus::Accepted,
                BookingStatus::Declined,
                BookingStatus::Completed,
                BookingStatus::Cancelled,
            ],
        };
    }

    public function allows(BookingStatus $status): bool
    {
        return in_array($status, $this->statuses(), true);
    }

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
