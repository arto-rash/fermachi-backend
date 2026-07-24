<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApprovalStatus;
use App\Enums\ListingType;
use App\Enums\UserRole;
use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreListingRequest;
use App\Http\Resources\ListingResource;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\ListingSubmittedNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * @group Provider: Listings
 *
 * CRUD for listings owned by the authenticated user. Any user can provide –
 * no special role is required. New and edited listings go to moderation
 * (approval_status = pending) before they appear in public discovery.
 */
class ProviderListingController extends Controller
{
    use Paginates;

    /** Content fields whose change requires re-moderation (availability alone does not). */
    private const CONTENT_KEYS = [
        'title', 'description', 'price', 'price_unit', 'currency', 'category_id', 'type',
        'photo_url', 'photos', 'video_url', 'attributes', 'quantity_available', 'unit',
        'current_lat', 'current_lng', 'service_radius_km',
    ];

    public function index(Request $request): AnonymousResourceCollection
    {
        return ListingResource::collection(
            $request->user()->listings()
                ->with(['category.parent.parent'])
                ->latest()
                ->paginate($this->perPage($request))
        );
    }

    public function store(StoreListingRequest $request): JsonResponse
    {
        $data = $this->withPhotos($request->validated());

        // Selling goods pays a real, taxable business through escrow, so the
        // first Goods listing needs a VÖEN on the member's seller profile.
        // Rentals and services (the farmer-provider path) are unaffected.
        if (($data['type'] ?? null) === ListingType::Goods->value && ! $request->user()->canSellGoods()) {
            throw ValidationException::withMessages([
                'voen' => [__('messages.voen_required')],
            ]);
        }

        $data['approval_status'] = ApprovalStatus::Pending->value;

        $listing = $request->user()->listings()->create($data);
        $this->notifyAdmins($listing);

        return ListingResource::make($listing->load(['category.parent.parent']))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Listing $listing): ListingResource
    {
        $this->authorize('view', $listing);

        return ListingResource::make(
            $listing->load(['provider', 'category.parent.parent'])
        );
    }

    public function update(StoreListingRequest $request, Listing $listing): ListingResource
    {
        $this->authorize('update', $listing);

        $listing->fill($this->withPhotos($request->validated()));

        // Editing content sends the listing back to moderation; flipping only the
        // availability (status) keeps it as-is so sellers can pause without a re-review.
        $needsReview = $listing->isDirty(self::CONTENT_KEYS);
        if ($needsReview) {
            $listing->approval_status = ApprovalStatus::Pending;
            $listing->approved_at = null;
            $listing->approved_by = null;
            $listing->rejection_reason = null;
        }

        $listing->save();

        if ($needsReview) {
            $this->notifyAdmins($listing);
        }

        return ListingResource::make($listing->load(['category.parent.parent']));
    }

    public function destroy(Request $request, Listing $listing): JsonResponse
    {
        $this->authorize('delete', $listing);
        $listing->delete();

        return response()->json(null, 204);
    }

    /** Map the `photo_urls` array onto the stored `photos` + legacy `photo_url`. */
    private function withPhotos(array $data): array
    {
        if (array_key_exists('photo_urls', $data)) {
            $photos = array_values(array_filter((array) ($data['photo_urls'] ?? [])));
            unset($data['photo_urls']);
            $data['photos'] = $photos;
            $data['photo_url'] = $photos[0] ?? null;
        }

        return $data;
    }

    private function notifyAdmins(Listing $listing): void
    {
        $admins = User::role(UserRole::Admin->value)->get();
        if ($admins->isNotEmpty()) {
            Notification::send($admins, new ListingSubmittedNotification($listing));
        }
    }
}
