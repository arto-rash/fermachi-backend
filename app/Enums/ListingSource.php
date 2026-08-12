<?php

namespace App\Enums;

/**
 * Where a listing came from.
 *
 * `fermachi` rows are posted by our own members and are fully transactable.
 * Everything else is an imported referral: it renders as a normal card, but the
 * only action it offers is a link out to the partner site. Bookings, payments,
 * reviews and premium are blocked server-side for non-fermachi sources.
 */
enum ListingSource: string
{
    case Fermachi = 'fermachi';
    case Tapagro = 'tapagro';
    case TapAz = 'tapaz';

    /** Imported from a partner catalogue: referral only, never transactable. */
    public function isExternal(): bool
    {
        return $this !== self::Fermachi;
    }

    /** Human label for the badge clients render on the card. */
    public function label(): string
    {
        return match ($this) {
            self::Fermachi => 'Fermachi',
            self::Tapagro => 'Tapagro',
            self::TapAz => 'tap.az',
        };
    }

    public static function values(): array
    {
        return array_map(fn ($c) => $c->value, self::cases());
    }
}
