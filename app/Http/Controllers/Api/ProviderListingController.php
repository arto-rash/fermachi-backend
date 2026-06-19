<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreListingRequest;
use App\Http\Resources\ListingResource;
use App\Models\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Provider: Listings
 *
 * CRUD for listings owned by the authenticated user. Any user can provide –
 * no special role is required.
 */
class ProviderListingController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return ListingResource::collection(
            $request->user()->listings()
                ->with(['operator', 'category'])
                ->latest()
                ->paginate(20)
        );
    }

    public function store(StoreListingRequest $request): JsonResponse
    {
        $listing = $request->user()->listings()->create($request->validated());

        return ListingResource::make($listing->load(['operator', 'category']))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Listing $listing): ListingResource
    {
        $this->authorize('view', $listing);

        return ListingResource::make(
            $listing->load(['provider', 'operator', 'category'])
        );
    }

    public function update(StoreListingRequest $request, Listing $listing): ListingResource
    {
        $this->authorize('update', $listing);

        $listing->update($request->validated());

        return ListingResource::make($listing->load(['operator', 'category']));
    }

    public function destroy(Request $request, Listing $listing): JsonResponse
    {
        $this->authorize('delete', $listing);
        $listing->delete();

        return response()->json(null, 204);
    }
}
