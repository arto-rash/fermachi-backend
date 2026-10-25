<?php

namespace App\Support;

use App\Models\Equipment;
use App\Models\User;

/**
 * "Nearby" follows the rayon (FLOWS.md "Traktor işi" → Rayon): when a member
 * moves to another rayon, their home goes to its centre (unless they also
 * sent a located point), and every tractor of theirs based in the old rayon
 * (its base's nearest place is the old slug) moves to the new centre, and
 * so does an operator profile's home there.
 * Tractors pinned somewhere else stay where they are.
 */
class RegionMove
{
    /**
     * The attributes to save on the user for a region change, and move the
     * tractors. Call before saving the user; returns the home to save.
     *
     * @return array{home_lat?: float, home_lng?: float}
     */
    public static function apply(User $user, ?string $old, ?string $new, bool $locatedHome = false): array
    {
        $center = Cities::center($new);
        if ($center === null || $old === $new) {
            return [];
        }
        [$lat, $lng] = $center;

        if ($old !== null) {
            Equipment::query()->where('user_id', $user->id)->whereNotNull('base_lat')->get(['id', 'base_lat', 'base_lng'])
                ->filter(fn (Equipment $e) => Cities::nearest((float) $e->base_lat, (float) $e->base_lng) === $old)
                ->each(fn (Equipment $e) => $e->forceFill(['base_lat' => $lat, 'base_lng' => $lng])->save());
            // The operator side starts from the same home.
            $p = $user->operatorProfile;
            if (! $locatedHome && $p?->home_lat !== null && Cities::nearest((float) $p->home_lat, (float) $p->home_lng) === $old) {
                $p->update(['home_lat' => $lat, 'home_lng' => $lng]);
            }
        }

        return $locatedHome ? [] : ['home_lat' => $lat, 'home_lng' => $lng];
    }
}
