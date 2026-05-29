<?php

namespace App\Policies;

use App\Models\Farm;
use App\Models\User;

class FarmPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isAdmin() ? true : null;
    }

    public function view(User $user, Farm $farm): bool
    {
        return $farm->user_id === $user->id;
    }

    public function update(User $user, Farm $farm): bool
    {
        return $farm->user_id === $user->id;
    }

    public function delete(User $user, Farm $farm): bool
    {
        return $farm->user_id === $user->id;
    }
}
