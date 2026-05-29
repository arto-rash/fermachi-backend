<?php

namespace App\Policies;

use App\Models\Tractor;
use App\Models\User;

class TractorPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isAdmin() ? true : null;
    }

    public function view(User $user, Tractor $tractor): bool
    {
        return true; // tractors are publicly discoverable
    }

    public function update(User $user, Tractor $tractor): bool
    {
        return $tractor->owner_id === $user->id;
    }

    public function delete(User $user, Tractor $tractor): bool
    {
        return $tractor->owner_id === $user->id;
    }
}
