<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApprovalStatus;
use App\Enums\AuctionStatus;
use App\Enums\ListingType;
use App\Enums\SaleMode;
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
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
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
        'title', 'description', 'price', 'price_unit', 'currency', 'category_id', 'type', 'sale_mode', 'lot_grade',
        'photo_url', 'photos', 'video_url', 'attributes', 'quantity_available', 'unit',
        'current_lat', 'current_lng', 'service_radius_km',
    ];

    public function index(Request $request): AnonymousResourceCollection
    {
        return ListingResource::collection(
            $request->user()->listings()
                ->with(['category.parent.parent', 'latestAuction'])
                ->latest()
                ->paginate($this->perPage($request))
        );
    }

    public function store(StoreListingRequest $request): JsonResponse
    {
        $data = $this->withPhotos(Arr::except($request->validated(), ['auction']));
        $auctionParams = $request->validated('auction');
        $isAuction = ($data['sale_mode'] ?? SaleMode::Fixed->value) === SaleMode::Auction->value;

        // Selling goods pays a real, taxable business through escrow, so the
        // first Goods listing needs a VÖEN on the member's seller profile.
        // Rentals and services (the farmer-provider path) are unaffected, and
        // so is an auction lot: a farmer selling a used tractor or a grain lot
        // rarely has a VÖEN, and admin approval is the safeguard there.
        if (($data['type'] ?? null) === ListingType::Goods->value && ! $isAuction && ! $request->user()->canSellGoods()) {
            throw ValidationException::withMessages([
                'voen' => [__('messages.voen_required')],
            ]);
        }

        $data['approval_status'] = ApprovalStatus::Pending->value;
        if ($isAuction) {
            // A lot has no fixed price: the auction row carries the numbers.
            $data['price'] = null;
            $data['price_unit'] = null;
        }

        $listing = DB::transaction(function () use ($request, $data, $isAuction, $auctionParams) {
            $listing = $request->user()->listings()->create($data);
            if ($isAuction) {
                $listing->auctions()->create([
                    'seller_id' => $request->user()->id,
                    'status' => AuctionStatus::Draft->value,
                    'event_id' => $auctionParams['event_id'] ?? null,
                    'starting_price' => (int) $auctionParams['starting_price'],
                    'reserve_price' => $auctionParams['reserve_price'] ?? null,
                    'buy_now_price' => $auctionParams['buy_now_price'] ?? null,
                    // A lot in a sale closes with the sale, so it carries no
                    // run length of its own.
                    'duration_days' => isset($auctionParams['event_id']) ? null : (int) $auctionParams['duration_days'],
                    'scheduled_start_at' => $auctionParams['scheduled_start_at'] ?? null,
                ]);
            }

            return $listing;
        });

        $this->notifyAdmins($listing);

        return ListingResource::make($listing->load(['category.parent.parent', 'latestAuction']))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Listing $listing): ListingResource
    {
        $this->authorize('view', $listing);

        return ListingResource::make(
            $listing->load(['provider', 'category.parent.parent', 'latestAuction'])
        );
    }

    public function update(StoreListingRequest $request, Listing $listing): ListingResource
    {
        $this->authorize('update', $listing);

        $listing->fill($this->withPhotos(Arr::except($request->validated(), ['auction'])));

        // A running (or settling) auction freezes the lot: bidders bid on what
        // they saw. Only a draft still awaiting approval may change.
        $auction = $listing->latestAuction;
        if ($auction && $auction->status->isActive() && $auction->status !== AuctionStatus::Draft
            && $listing->isDirty(self::CONTENT_KEYS)) {
            throw ValidationException::withMessages([
                'listing' => [__('messages.auction_locked')],
            ]);
        }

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

        if ($auction && $auction->status === AuctionStatus::Draft) {
            if ($listing->sale_mode === SaleMode::Auction && $request->filled('auction')) {
                $params = $request->validated('auction');
                $auction->update([
                    'event_id' => $params['event_id'] ?? null,
                    'starting_price' => (int) $params['starting_price'],
                    'reserve_price' => $params['reserve_price'] ?? null,
                    'buy_now_price' => $params['buy_now_price'] ?? null,
                    'duration_days' => isset($params['event_id']) ? null : (int) $params['duration_days'],
                    'scheduled_start_at' => $params['scheduled_start_at'] ?? null,
                ]);
            } elseif ($listing->sale_mode !== SaleMode::Auction) {
                // Switched back to a fixed price before approval: drop the draft run.
                $auction->delete();
            }
        }

        if ($needsReview) {
            $this->notifyAdmins($listing);
        }

        return ListingResource::make($listing->load(['category.parent.parent', 'latestAuction']));
    }

    public function destroy(Request $request, Listing $listing): JsonResponse
    {
        $this->authorize('delete', $listing);

        // Bidders have a stake in a lot the moment they bid, and a sold lot has
        // an order behind it; neither may vanish under them.
        $blocking = $listing->auctions()
            ->where(fn ($q) => $q
                ->where('bid_count', '>', 0)
                ->orWhereIn('status', [AuctionStatus::Live->value, AuctionStatus::Sold->value, AuctionStatus::ReserveNotMet->value]))
            ->exists();
        if ($blocking) {
            throw ValidationException::withMessages([
                'listing' => [__('messages.auction_has_bids')],
            ]);
        }

        DB::transaction(function () use ($listing) {
            // Free the lot for good: an open draft/scheduled run goes with it.
            $listing->auctions()
                ->whereIn('status', [AuctionStatus::Draft->value, AuctionStatus::Scheduled->value])
                ->update(['status' => AuctionStatus::Cancelled->value, 'cancelled_at' => now(), 'cancellation_reason' => 'listing_deleted']);
            $listing->delete();
        });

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
