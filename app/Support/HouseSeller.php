<?php

namespace App\Support;

use App\Models\Setting;
use App\Models\User;

/**
 * The account Fermachi's own stock is listed under, used when an admin posts a
 * listing without naming a seller. Its id lives in `settings` (written by the
 * create_house_seller_account migration) so nothing hard-codes it.
 */
class HouseSeller
{
    public static function id(): ?int
    {
        $id = Setting::getValue('house_seller_id');

        return is_numeric($id) ? (int) $id : null;
    }

    /** The house account, or null if the migration has not run here yet. */
    public static function user(): ?User
    {
        $id = static::id();

        return $id === null ? null : User::find($id);
    }

    public static function isHouse(?User $user): bool
    {
        return $user !== null && $user->id === static::id();
    }
}
