<?php

namespace App\Http\Controllers\Api;

use App\Actions\Listings\CreateListing;
use App\Enums\AdminAction;
use App\Enums\ApprovalStatus;
use App\Enums\AuctionStatus;
use App\Enums\SaleMode;
use App\Enums\UserRole;
use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreListingRequest;
use App\Http\Resources\ListingResource;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\ListingSubmittedNotification;
use App\Support\AdminAudit;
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
        'city', 'current_lat', 'current_lng', 'service_radius_km',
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

    public function store(StoreListingRequest $request, CreateListing $create): JsonResponse
    {
        $listing = $create(
            seller: $request->user(),
            data: $this->withPhotos(Arr::except($request->validated(), ['auction'])),
            auctionParams: $request->validated('auction'),
        );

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
        //
        // The exception is a lot nobody has bid on yet, which staff may still
        // correct: with no bids there is no expectation to betray, and stock
        // posted from a supplier's sheet routinely needs its photograph or its
        // name fixed after it goes up. One bid and it is frozen for everyone.
        $auction = $listing->latestAuction;
        $staffMayStillFix = $request->user()->isAdmin() && $auction && $auction->bid_count === 0;
        if ($auction && $auction->status->isActive() && $auction->status !== AuctionStatus::Draft
            && ! $staffMayStillFix
            && $listing->isDirty(self::CONTENT_KEYS)) {
            throw ValidationException::withMessages([
                'listing' => [__('messages.auction_locked')],
            ]);
        }

        // Editing content sends the listing back to moderation; flipping only the
        // availability (status) keeps it as-is so sellers can pause without a re-review.
        $needsReview = $listing->isDirty(self::CONTENT_KEYS) && ! $request->user()->isAdmin();
        // Staff correcting someone else's listing is logged; their own is not.
        $staffEdit = $request->user()->isAdmin() && $listing->provider_id !== $request->user()->id
            ? array_keys($listing->getDirty())
            : [];
        if ($needsReview) {
            $listing->submitted_at = now();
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

        if ($staffEdit !== []) {
            AdminAudit::record($request->user(), AdminAction::ListingEdited, AdminAudit::LISTING, $listing->id, $listing->title, [
                'fields' => $staffEdit,
            ]);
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

        if (array_key_exists('photo_originals', $data)) {
            $data['photos_original'] = array_values(array_filter((array) ($data['photo_originals'] ?? [])));
            unset($data['photo_originals']);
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
