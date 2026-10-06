<?php

namespace App\Http\Controllers\Api;

use App\Actions\Listings\CreateListing;
use App\Enums\AdminAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminStoreListingRequest;
use App\Http\Resources\ListingResource;
use App\Models\User;
use App\Notifications\ListingCreatedForMemberNotification;
use App\Support\AdminAudit;
use App\Support\HouseSeller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * @group Admin: Listings
 *
 * Staff posting stock: Fermachi's own goods and lots, or a listing taken over
 * the phone from a member who is not going to fill the form in themselves.
 *
 * The listing is live at once. An admin is the approver, so sending it to the
 * moderation queue would only be them queueing work for themselves.
 */
class AdminListingController extends Controller
{
    public function store(AdminStoreListingRequest $request, CreateListing $create): JsonResponse
    {
        $seller = $this->seller($request->validated('provider_id'));

        $data = Arr::except($request->validated(), ['auction', 'provider_id']);
        if (array_key_exists('photo_urls', $data)) {
            $photos = array_values(array_filter((array) ($data['photo_urls'] ?? [])));
            unset($data['photo_urls']);
            $data['photos'] = $photos;
            $data['photo_url'] = $photos[0] ?? null;
        }

        $listing = $create(
            seller: $seller,
            data: $data,
            auctionParams: $request->validated('auction'),
            approvedBy: $request->user(),
        );

        // Somebody else's name is now on a public listing carrying a
        // commission, so they hear about it. The house account is us.
        if (! HouseSeller::isHouse($seller)) {
            $seller->notify(new ListingCreatedForMemberNotification($listing));
        }

        AdminAudit::record($request->user(), AdminAction::ListingCreated, AdminAudit::LISTING, $listing->id, $listing->title, [
            'seller_id' => $seller->id,
            'seller' => $seller->name,
            'sale_mode' => $listing->sale_mode?->value,
        ]);

        return ListingResource::make($listing->load(['category.parent.parent', 'latestAuction', 'provider']))
            ->response()
            ->setStatusCode(201);
    }

    /** The named member, or Fermachi's own account when none was named. */
    private function seller(?int $providerId): User
    {
        if ($providerId !== null) {
            return User::findOrFail($providerId);
        }

        $house = HouseSeller::user();
        if ($house === null) {
            throw ValidationException::withMessages([
                'provider_id' => [__('messages.house_seller_missing')],
            ]);
        }

        return $house;
    }
}
