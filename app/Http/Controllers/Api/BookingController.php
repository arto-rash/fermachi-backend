<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingStatus;
use App\Enums\ListingStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\AcceptBookingRequest;
use App\Http\Requests\CompleteBookingRequest;
use App\Http\Requests\StoreBookingRequest;
use App\Http\Requests\StoreReviewRequest;
use App\Http\Resources\BookingResource;
use App\Http\Resources\ReviewResource;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Conversation;
use App\Models\Farm;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\NearbyRequestNotification;
use App\Notifications\RequestClaimedNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * @group Bookings
 *
 * Bookings cover scheduled rental/service jobs (`kind=booking`) and goods
 * purchases (`kind=order`).
 */
class BookingController extends Controller
{
    protected const RELATIONS = ['customer', 'provider', 'operator', 'farm', 'category', 'listing'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $query = Booking::query()
            ->with(self::RELATIONS)
            ->forUser($user);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('kind')) {
            $query->where('kind', $request->string('kind'));
        }

        if ($role = $request->string('role')->toString()) {
            match ($role) {
                'customer' => $query->where('customer_id', $user->id),
                'provider' => $query->where('provider_id', $user->id),
                'operator' => $query->where('operator_id', $user->id),
                default => null,
            };
        }

        return BookingResource::collection($query->latest()->paginate(20));
    }

    public function store(StoreBookingRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = $request->user();

        // No listing → an open request broadcast to nearby providers/operators.
        if (empty($data['listing_id'])) {
            return $this->storeOpenRequest($request, $data, $user);
        }

        $listing = Listing::findOrFail($data['listing_id']);
        $kind = $listing->type->bookingKind();

        // Resolve job/delivery location: explicit coordinates win, else the farm's.
        $lat = $data['location_lat'] ?? null;
        $lng = $data['location_lng'] ?? null;
        if (($lat === null || $lng === null) && ! empty($data['farm_id'])) {
            $farm = Farm::find($data['farm_id']);
            $lat = $farm?->latitude;
            $lng = $farm?->longitude;
        }

        $booking = Booking::create([
            'kind' => $kind->value,
            'customer_id' => $user->id,
            'provider_id' => $listing->provider_id,
            'operator_id' => $listing->type->isScheduled() ? $listing->operator_id : null,
            'listing_id' => $listing->id,
            'category_id' => $listing->category_id,
            'farm_id' => $data['farm_id'] ?? null,
            'status' => BookingStatus::Pending->value,
            'scheduled_for' => $data['scheduled_for'] ?? null,
            'estimated_hectares' => $data['estimated_hectares'] ?? null,
            'estimated_hours' => $data['estimated_hours'] ?? null,
            'quantity' => $data['quantity'] ?? null,
            'unit_price' => $listing->price,
            'currency' => $listing->currency ?? 'AZN',
            'location_lat' => $lat,
            'location_lng' => $lng,
            'location_address' => $data['location_address'] ?? null,
            'notes' => $data['notes'] ?? null,
            'quoted_price' => $this->estimatePrice($listing, $data),
        ]);

        return BookingResource::make($booking->load(self::RELATIONS))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Create an open request (no listing yet) and notify nearby providers/operators.
     *
     * @param  array<string, mixed>  $data
     */
    protected function storeOpenRequest(StoreBookingRequest $request, array $data, User $user): JsonResponse
    {
        $category = Category::findOrFail($data['category_id']);

        $lat = $data['location_lat'] ?? null;
        $lng = $data['location_lng'] ?? null;
        if (($lat === null || $lng === null) && ! empty($data['farm_id'])) {
            $farm = Farm::find($data['farm_id']);
            $lat = $farm?->latitude;
            $lng = $farm?->longitude;
        }

        $booking = Booking::create([
            'kind' => $category->type->bookingKind()->value,
            'customer_id' => $user->id,
            'provider_id' => null,
            'listing_id' => null,
            'category_id' => $category->id,
            'farm_id' => $data['farm_id'] ?? null,
            'status' => BookingStatus::Pending->value,
            'scheduled_for' => $data['scheduled_for'] ?? null,
            'estimated_hectares' => $data['estimated_hectares'] ?? null,
            'estimated_hours' => $data['estimated_hours'] ?? null,
            'quantity' => $data['quantity'] ?? null,
            'currency' => 'AZN',
            'location_lat' => $lat,
            'location_lng' => $lng,
            'location_address' => $data['location_address'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        $this->notifyNearbyProviders($booking);

        return BookingResource::make($booking->load(self::RELATIONS))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Open requests near a provider — ones they could claim. Ordered nearest-first.
     */
    public function openRequests(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'radius_km' => ['nullable', 'numeric', 'between:1,500'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $user = $request->user();

        $query = Booking::query()
            ->with(['customer', 'category', 'farm'])
            ->open()
            ->where('customer_id', '!=', $user->id); // never your own request

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }

        if ($request->filled('lat') && $request->filled('lng')) {
            $query->withinLocation(
                (float) $request->input('lat'),
                (float) $request->input('lng'),
                (float) $request->input('radius_km', 100),
            );
        } else {
            $query->latest();
        }

        return BookingResource::collection(
            $query->paginate($request->integer('per_page', 20))
        );
    }

    /**
     * A provider/operator claims an open request: becomes its provider, opens chat.
     */
    public function claim(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('claim', $booking);

        $user = $request->user();

        DB::transaction(function () use ($booking, $user) {
            $booking->update([
                'provider_id' => $user->id,
                'operator_id' => $user->hasRole(UserRole::Operator->value) ? $user->id : $booking->operator_id,
                'status' => BookingStatus::Accepted->value,
            ]);

            $this->ensureConversation($booking, $user->id);
        });

        $booking->refresh()->loadMissing('provider');
        $booking->customer->notify(new RequestClaimedNotification($booking));

        return BookingResource::make($booking->load(self::RELATIONS));
    }

    public function show(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('view', $booking);

        return BookingResource::make($booking->load(self::RELATIONS));
    }

    public function accept(AcceptBookingRequest $request, Booking $booking): BookingResource
    {
        $this->authorize('accept', $booking);

        $data = $request->validated();

        DB::transaction(function () use ($booking, $data, $request) {
            $booking->update([
                'operator_id' => $data['operator_id'] ?? $booking->operator_id,
                'status' => BookingStatus::Accepted->value,
                'quoted_price' => $data['quoted_price'] ?? $booking->quoted_price,
                'scheduled_for' => $data['scheduled_for'] ?? $booking->scheduled_for,
            ]);

            // Reserve a rented/serviced asset; goods stay listed until fulfilled.
            if (! $booking->isOrder() && $booking->listing) {
                $booking->listing->update(['status' => ListingStatus::Busy->value]);
            }

            $this->ensureConversation($booking, $request->user()->id);
        });

        return BookingResource::make($booking->fresh()->load(self::RELATIONS));
    }

    public function decline(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('decline', $booking);

        $booking->update([
            'status' => BookingStatus::Declined->value,
            'cancellation_reason' => $request->input('reason'),
        ]);

        return BookingResource::make($booking);
    }

    public function start(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('start', $booking);

        $booking->update([
            'status' => BookingStatus::InProgress->value,
            'started_at' => now(),
        ]);

        return BookingResource::make($booking);
    }

    public function complete(CompleteBookingRequest $request, Booking $booking): BookingResource
    {
        $this->authorize('complete', $booking);

        DB::transaction(function () use ($booking, $request) {
            $booking->update([
                ...$request->validated(),
                'status' => BookingStatus::Completed->value,
                'completed_at' => now(),
            ]);

            $this->releaseListing($booking);
        });

        return BookingResource::make($booking->fresh()->load(self::RELATIONS));
    }

    public function cancel(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('cancel', $booking);

        $booking->update([
            'status' => BookingStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancellation_reason' => $request->input('reason'),
        ]);

        if (! $booking->isOrder()
            && $booking->listing
            && $booking->listing->status === ListingStatus::Busy) {
            $booking->listing->update(['status' => ListingStatus::Available->value]);
        }

        return BookingResource::make($booking);
    }

    public function review(StoreReviewRequest $request, Booking $booking): JsonResponse
    {
        $this->authorize('review', $booking);

        $user = $request->user();
        $isCustomer = $user->id === $booking->customer_id;
        $reviewee = $isCustomer ? $booking->provider_id : $booking->customer_id;
        $direction = $isCustomer ? 'customer_to_provider' : 'provider_to_customer';
        $listingId = $isCustomer ? $booking->listing_id : null;

        abort_if($reviewee === null, 422, 'Booking has no counterparty to review.');

        $review = $booking->reviews()->create([
            'reviewer_id' => $user->id,
            'reviewee_id' => $reviewee,
            'listing_id' => $listingId,
            'rating' => $request->integer('rating'),
            'comment' => $request->input('comment'),
            'direction' => $direction,
        ]);

        $this->recalculateRatings($reviewee, $listingId);

        return ReviewResource::make($review->load(['reviewer', 'reviewee']))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Return a reserved listing to availability, and draw down goods inventory.
     */
    protected function releaseListing(Booking $booking): void
    {
        $listing = $booking->listing;
        if (! $listing) {
            return;
        }

        if (! $booking->isOrder()) {
            if ($listing->status === ListingStatus::Busy) {
                $listing->update(['status' => ListingStatus::Available->value]);
            }

            return;
        }

        // Goods order: decrement available stock, flag out-of-stock when empty.
        if ($listing->quantity_available !== null && $booking->quantity) {
            $remaining = max(0, (float) $listing->quantity_available - (float) $booking->quantity);
            $listing->update([
                'quantity_available' => $remaining,
                'status' => $remaining <= 0 ? ListingStatus::OutOfStock->value : $listing->status->value,
            ]);
        }
    }

    protected function ensureConversation(Booking $booking, int $owningUserId): void
    {
        $conversation = $booking->conversation ?: Conversation::create([
            'booking_id' => $booking->id,
            'subject' => 'Booking '.$booking->reference,
            'last_message_at' => now(),
        ]);

        $userIds = array_filter([
            $booking->customer_id, $booking->provider_id, $booking->operator_id, $owningUserId,
        ]);
        $conversation->participants()->syncWithoutDetaching($userIds);
    }

    /**
     * Notify candidates near an open request: providers with an available listing
     * in the same category within range, plus operators whose home is in range.
     */
    protected function notifyNearbyProviders(Booking $booking, float $radiusKm = 100): void
    {
        if ($booking->location_lat === null || $booking->location_lng === null) {
            return;
        }

        $lat = (float) $booking->location_lat;
        $lng = (float) $booking->location_lng;
        $haversine = '6371 * acos(cos(radians(?)) * cos(radians(%1$s)) * cos(radians(%2$s) - radians(?)) + sin(radians(?)) * sin(radians(%1$s)))';

        $providerIds = Listing::query()
            ->available()
            ->where('category_id', $booking->category_id)
            ->whereNotNull('current_lat')
            ->whereRaw(sprintf($haversine, 'current_lat', 'current_lng').' <= ?', [$lat, $lng, $lat, $radiusKm])
            ->pluck('provider_id');

        $operatorIds = User::query()
            ->role(UserRole::Operator->value)
            ->whereNotNull('home_lat')
            ->whereRaw(sprintf($haversine, 'home_lat', 'home_lng').' <= ?', [$lat, $lng, $lat, $radiusKm])
            ->pluck('id');

        $recipientIds = $providerIds->merge($operatorIds)
            ->unique()
            ->reject(fn ($id) => (int) $id === (int) $booking->customer_id);

        if ($recipientIds->isEmpty()) {
            return;
        }

        $recipients = User::query()->whereIn('id', $recipientIds)->get();
        Notification::send($recipients, new NearbyRequestNotification($booking));
    }

    /**
     * Price-unit-aware estimate: price × the relevant quantity dimension,
     * or a flat price for per_trip / per_day units.
     */
    protected function estimatePrice(Listing $listing, array $data): ?float
    {
        if ($listing->price === null || $listing->price_unit === null) {
            return null;
        }

        $price = (float) $listing->price;
        $field = $listing->price_unit->multiplierField();

        if ($field === null) {
            return round($price, 2);
        }

        $qty = match ($field) {
            'hours' => (float) ($data['estimated_hours'] ?? 0),
            'hectares' => (float) ($data['estimated_hectares'] ?? 0),
            'quantity' => (float) ($data['quantity'] ?? 0),
            default => 0.0,
        };

        return $qty > 0 ? round($price * $qty, 2) : null;
    }

    protected function recalculateRatings(?int $userId, ?int $listingId): void
    {
        if ($userId) {
            $stats = DB::table('reviews')->where('reviewee_id', $userId)
                ->selectRaw('AVG(rating) as avg, COUNT(*) as cnt')->first();

            DB::table('users')->where('id', $userId)->update([
                'rating_avg' => round((float) ($stats->avg ?? 0), 2),
                'rating_count' => (int) ($stats->cnt ?? 0),
            ]);
        }

        if ($listingId) {
            $stats = DB::table('reviews')->where('listing_id', $listingId)
                ->selectRaw('AVG(rating) as avg, COUNT(*) as cnt')->first();

            DB::table('listings')->where('id', $listingId)->update([
                'rating_avg' => round((float) ($stats->avg ?? 0), 2),
                'rating_count' => (int) ($stats->cnt ?? 0),
            ]);
        }
    }
}
