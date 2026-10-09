<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSellerProfileRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;

/**
 * @group Seller
 *
 * The authenticated member's supplier (təchizatçı) business identity. Created
 * during the registration wizard when "seller" is chosen, and editable later
 * from Profile — where a member adds the VÖEN their first sale needs.
 */
class SellerProfileController extends Controller
{
    /** Upsert the caller's seller profile (business name, VÖEN, product types). */
    public function store(StoreSellerProfileRequest $request): UserResource
    {
        $data = $request->validated();
        // Product types are replaced only when sent: a client that edits just
        // the name or VÖEN must not wipe them by leaving the field out.
        $categoryIds = array_key_exists('category_ids', $data) ? ($data['category_ids'] ?? []) : null;
        unset($data['category_ids']);

        $user = $request->user();

        $profile = $user->sellerProfile()->updateOrCreate([], [
            'business_name' => $data['business_name'],
            'voen' => $data['voen'] ?? null,
        ]);
        if ($categoryIds !== null) {
            $profile->categories()->sync($categoryIds);
        }

        // Selecting a seller profile also marks the member as a seller, so the
        // flag and the profile can never drift apart.
        if (! $user->is_seller) {
            $user->forceFill(['is_seller' => true])->save();
        }

        return UserResource::make($user->fresh()->load(['sellerProfile.categories', 'ownerProfile']));
    }

    /** The caller's seller profile as part of their user payload. */
    public function show(Request $request): UserResource
    {
        return UserResource::make($request->user()->load(['sellerProfile.categories', 'ownerProfile']));
    }
}
