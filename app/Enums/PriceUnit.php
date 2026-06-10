<?php

namespace App\Enums;

enum PriceUnit: string
{
    case PerHour = 'per_hour';
    case PerDay = 'per_day';
    case PerHectare = 'per_hectare';
    case PerTrip = 'per_trip';
    case PerItem = 'per_item';
    case PerKg = 'per_kg';

    /**
     * The quantity dimension a price of this unit multiplies against.
     * Returns a logical token resolved against booking input during pricing,
     * or null when the price is flat (per_trip / per_day).
     *
     * @return 'hours'|'hectares'|'quantity'|null
     */
    public function multiplierField(): ?string
    {
        return match ($this) {
            self::PerHour => 'hours',
            self::PerHectare => 'hectares',
            // per_item/kg quantity, plus per_day = number of days and
            // per_trip = number of trips (all multiply price × amount).
            self::PerItem, self::PerKg, self::PerDay, self::PerTrip => 'quantity',
        };
    }

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
