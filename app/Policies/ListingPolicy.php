<?php

namespace App\Policies;

use App\Models\Listing;
use App\Models\User;

class ListingPolicy
{
    public function before(User $user, string $ability, mixed $listing = null): ?bool
    {
        // Imported partner rows are owned by the importer: an edit here would be
        // silently overwritten on the next sync, so nobody gets to write them -
        // admins included, which is why this sits ahead of the admin bypass.
        if ($listing instanceof Listing && $listing->isExternal() && in_array($ability, ['update', 'delete'], true)) {
            return false;
        }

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
