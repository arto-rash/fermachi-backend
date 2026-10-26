<?php

namespace App\Policies;

use App\Models\Equipment;
use App\Models\User;

class EquipmentPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isAdmin() ? true : null;
    }

    /** The owner, or a driver its company assigned to it. */
    public function view(User $user, Equipment $equipment): bool
    {
        return $equipment->user_id === $user->id
            || $equipment->operators()->whereKey($user->id)->exists();
    }

    public function update(User $user, Equipment $equipment): bool
    {
        return $equipment->user_id === $user->id;
    }

    public function delete(User $user, Equipment $equipment): bool
    {
        return $equipment->user_id === $user->id;
    }
}
