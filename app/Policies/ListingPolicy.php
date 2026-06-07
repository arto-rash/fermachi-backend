<?php

namespace App\Policies;

use App\Models\Listing;
use App\Models\User;

class ListingPolicy
{
    public function before(User $user): ?bool
    {
        return $user->isAdmin() ? true : null;
    }

    public function view(?User $user, Listing $listing): bool
    {
        return true; // listings are publicly discoverable
    }

    public function create(User $user): bool
    {
        return true; // any authenticated user can provide
    }

    public function update(User $user, Listing $listing): bool
    {
        return $listing->provider_id === $user->id;
    }

    public function delete(User $user, Listing $listing): bool
    {
        return $listing->provider_id === $user->id;
    }
}
