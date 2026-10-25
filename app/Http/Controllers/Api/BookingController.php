<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Requests\AcceptBookingRequest;
use App\Http\Requests\CompleteBookingRequest;
use App\Http\Requests\ProposePriceRequest;
use App\Http\Requests\StoreBookingRequest;
use App\Http\Requests\StoreReviewRequest;
use App\Http\Resources\BookingResource;
use App\Http\Resources\ReviewResource;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Farm;
use App\Models\JobOffer;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\BookingAcceptedNotification;
use App\Notifications\BookingCancelledNotification;
use App\Notifications\BookingCompletedNotification;
use App\Notifications\BookingRequestedNotification;
use App\Notifications\BookingWithdrawnNotification;
use App\Notifications\NearbyRequestNotification;
use App\Notifications\PriceAgreedNotification;
use App\Notifications\PriceProposedNotification;
use App\Notifications\RequestClaimedNotification;
use App\Notifications\TractorJobNotification;
use App\Services\Payment\PaymentGateway;
use App\Services\TractorJobLifecycle;
use App\Support\BookingConversation;
use App\Support\TractorMatching;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * @group Bookings
 *
 * Bookings cover scheduled rental/service jobs (`kind=booking`) and goods
 * purchases (`kind=order`).
 */
class BookingController extends Controller
{
    use Paginates;

    public function __construct(protected PaymentGateway $gateway, protected TractorJobLifecycle $tractor) {}

    // `*.roles` eager-loads each user's roles so UserResource::getRoleNames()
    // doesn't fire a query per serialized user (N+1 on the bookings list).
    protected const RELATIONS = ['customer.roles', 'provider.roles', 'farm', 'category', 'listing', 'auction', 'payments', 'reviews', 'equipment', 'operator'];

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $query = Booking::query()
            ->with(self::RELATIONS)
            // Tractor jobs: how many offers wait (the farmer's "pick an offer").
            ->withCount(['offers' => fn ($o) => $o->where('status', JobOffer::PENDING)])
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

        return BookingResource::collection($query->latest()->paginate($this->perPage($request)));
    }

    public function store(StoreBookingRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = $request->user();

        // No listing → an open request broadcast to nearby providers.
        if (empty($data['listing_id'])) {
            return $this->storeOpenRequest($request, $data, $user);
        }

        $listing = Listing::findOrFail($data['listing_id']);
        $kind = $listing->type->bookingKind();

        $farm = ! empty($data['farm_id']) ? Farm::find($data['farm_id']) : null;

        // Resolve job/delivery location: explicit coordinates win, else the farm's.
        $lat = $data['location_lat'] ?? $farm?->latitude;
        $lng = $data['location_lng'] ?? $farm?->longitude;

        // Field work on a registered farm defaults to the farm's full area.
        if ($kind !== BookingKind::Order
            && empty($data['estimated_hectares'])
            && $farm?->size_hectares !== null) {
            $data['estimated_hectares'] = (float) $farm->size_hectares;
        }

        $booking = Booking::create([
            'kind' => $kind->value,
            'customer_id' => $user->id,
            'provider_id' => $listing->provider_id,
            'listing_id' => $listing->id,
            'category_id' => $listing->category_id,
            'farm_id' => $data['farm_id'] ?? null,
            'status' => BookingStatus::Pending->value,
            'scheduled_for' => $data['scheduled_for'] ?? null,
            'estimated_hectares' => $data['estimated_hectares'] ?? null,
            'estimated_hours' => $data['estimated_hours'] ?? null,
            'quantity' => $data['quantity'] ?? null,
            'unit_price' => $listing->price,
            // Goods orders carry a delivery choice; buyer pickup is the free default.
            'delivery_method' => $kind === BookingKind::Order
                ? ($data['delivery_method'] ?? 'pickup')
                : null,
            'currency' => $listing->currency ?? 'AZN',
            'location_lat' => $lat,
            'location_lng' => $lng,
            'location_address' => $data['location_address'] ?? null,
            'notes' => $data['notes'] ?? null,
            'quoted_price' => $this->estimatePrice($listing, $data),
        ]);

        $booking->load(self::RELATIONS);
        $booking->provider?->notify(new BookingRequestedNotification($booking));

        return BookingResource::make($booking)
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Create an open request (no listing yet) and notify nearby providers.
     *
     * @param  array<string, mixed>  $data
     */
    protected function storeOpenRequest(StoreBookingRequest $request, array $data, User $user): JsonResponse
    {
        $category = Category::findOrFail($data['category_id']);

        // Tractor work goes through the tractor-job flow once it's open.
        if (config('marketplace.tractor.enabled') && isset(TractorMatching::tractorFlowCategoryIds()[$category->id])) {
            throw ValidationException::withMessages(['code' => ['tractor_use_new_flow'], 'category_id' => [__('messages.tractor_use_new_flow')]]);
        }

        $farm = ! empty($data['farm_id']) ? Farm::find($data['farm_id']) : null;

        $lat = $data['location_lat'] ?? $farm?->latitude;
        $lng = $data['location_lng'] ?? $farm?->longitude;

        // Field work on a registered farm defaults to the farm's full area.
        if ($category->type->bookingKind() !== BookingKind::Order
            && empty($data['estimated_hectares'])
            && $farm?->size_hectares !== null) {
            $data['estimated_hectares'] = (float) $farm->size_hectares;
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
     * Open requests near a provider – ones they could claim. Ordered nearest-first.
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
            ->with(['customer.roles', 'category', 'farm'])
            ->open()
            ->where('customer_id', '!=', $user->id) // never your own request
            // Hide expired requests – their scheduled time has already passed.
            ->where(fn ($q) => $q->whereNull('scheduled_for')->orWhere('scheduled_for', '>=', now()));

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
     * A provider claims an open request: becomes its provider, opens chat.
     * They may include an opening price proposal for the customer to agree to.
     */
    public function claim(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('claim', $booking);

        $data = $request->validate([
            'quoted_price' => ['nullable', 'numeric', 'min:0.01', 'max:9999999'],
        ]);

        $user = $request->user();

        DB::transaction(function () use ($booking, $user, $data) {
            $booking->update([
                'provider_id' => $user->id,
                'status' => BookingStatus::Accepted->value,
                ...(isset($data['quoted_price']) ? [
                    'quoted_price' => $data['quoted_price'],
                    'price_proposed_by' => $user->id,
                    'agreed_price' => null,
                    'price_agreed_at' => null,
                ] : []),
            ]);

            $this->ensureConversation($booking);
        });

        $booking->refresh()->loadMissing('provider');
        $booking->customer->notify(new RequestClaimedNotification($booking));

        return BookingResource::make($booking->load(self::RELATIONS));
    }

    public function show(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('view', $booking);
        $booking->load(self::RELATIONS);

        // The tractor side looking at an open job sees it as on the open-jobs
        // feed: whether they can take it, else why.
        $user = $request->user();
        if ($booking->isTractorJob() && $booking->status === BookingStatus::Pending && $user->isTractorSide()
            && $user->id !== $booking->customer_id) {
            TractorMatching::describeForTaker($booking, $user, TractorMatching::baseTractors($user));
        }

        return BookingResource::make($booking);
    }

    public function accept(AcceptBookingRequest $request, Booking $booking): BookingResource
    {
        $this->authorize('accept', $booking);

        $data = $request->validated();

        // No double-booking: a rented/serviced asset already reserved by another
        // active job cannot be accepted into a second one.
        if (! $booking->isOrder()
            && $booking->listing
            && $booking->listing->status === ListingStatus::Busy) {
            abort(422, 'This listing is already busy with another job.');
        }

        // Goods: don't accept an order the stock can no longer cover.
        if ($booking->isOrder()
            && $booking->listing
            && $booking->listing->quantity_available !== null
            && $booking->quantity !== null
            && (float) $booking->quantity > (float) $booking->listing->quantity_available) {
            abort(422, 'Not enough stock left to fulfil this order.');
        }

        DB::transaction(function () use ($booking, $data, $request) {
            $quoted = isset($data['quoted_price']) ? (float) $data['quoted_price'] : null;

            // Pricing on accept: confirming the existing quote (or accepting a
            // listing-priced booking as-is) locks the agreement; quoting a
            // different amount is a proposal the customer still has to agree to.
            $priceChanged = $quoted !== null
                && ($booking->quoted_price === null || $quoted !== (float) $booking->quoted_price);

            // Rescheduling needs CONSENT: a different time from the provider is
            // a proposal the customer must agree to, never a silent change.
            $newTime = isset($data['scheduled_for'])
                && (! $booking->scheduled_for
                    || ! $booking->scheduled_for->equalTo($data['scheduled_for']));

            // Seller-delivery fee is part of the terms too – setting/changing it
            // requires the customer's agreement, same as the price.
            $deliveryFee = isset($data['delivery_fee']) ? (float) $data['delivery_fee'] : null;
            $deliveryChanged = $deliveryFee !== null
                && $booking->delivery_method === 'seller_delivery'
                && ($booking->delivery_fee === null || $deliveryFee !== (float) $booking->delivery_fee);

            if ($priceChanged || $newTime || $deliveryChanged) {
                $fields = [
                    'price_proposed_by' => $request->user()->id,
                    'agreed_price' => null,
                    'price_agreed_at' => null,
                ];
                if ($priceChanged) {
                    $fields['quoted_price'] = $quoted;
                }
                if ($newTime) {
                    $fields['proposed_scheduled_for'] = $data['scheduled_for'];
                }
                if ($deliveryChanged) {
                    $fields['delivery_fee'] = $deliveryFee;
                }
            } elseif ($booking->quoted_price !== null && ! $booking->hasAgreedPrice()) {
                $fields = [
                    'agreed_price' => $booking->quoted_price,
                    'price_agreed_at' => now(),
                ];
            } else {
                $fields = [];
            }

            $booking->update([
                'status' => BookingStatus::Accepted->value,
                ...$fields,
            ]);

            // Reserve a rented/serviced asset; goods stay listed until fulfilled.
            if (! $booking->isOrder() && $booking->listing) {
                $booking->listing->update(['status' => ListingStatus::Busy->value]);
            }

            $this->ensureConversation($booking);
        });

        $booking->refresh()->load(self::RELATIONS);
        $booking->customer?->notify(new BookingAcceptedNotification($booking));

        return BookingResource::make($booking);
    }

    /**
     * Either party proposes (or counter-proposes) new terms – a price, a new
     * time, or both. Any previous agreement is voided until the other side
     * agrees to the new terms.
     */
    public function proposePrice(ProposePriceRequest $request, Booking $booking): BookingResource
    {
        $this->authorize('proposePrice', $booking);

        $user = $request->user();
        $data = $request->validated();

        $booking->update([
            ...(isset($data['price']) ? ['quoted_price' => $data['price']] : []),
            ...(isset($data['scheduled_for']) ? ['proposed_scheduled_for' => $data['scheduled_for']] : []),
            ...(isset($data['delivery_fee']) && $booking->delivery_method === 'seller_delivery'
                ? ['delivery_fee' => $data['delivery_fee']] : []),
            'price_proposed_by' => $user->id,
            'agreed_price' => null,
            'price_agreed_at' => null,
        ]);

        $booking->load(self::RELATIONS);
        $counterparty = $user->id === $booking->customer_id ? $booking->provider : $booking->customer;
        $counterparty?->notify(new PriceProposedNotification($booking, $user));

        return BookingResource::make($booking);
    }

    /**
     * The counterparty accepts the proposed terms – the price is locked
     * (`final_price` will be this amount) and any proposed new time becomes
     * the real schedule.
     */
    public function agreePrice(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('agreePrice', $booking);

        $booking->update([
            ...($booking->quoted_price !== null ? [
                'agreed_price' => $booking->quoted_price,
                'price_agreed_at' => now(),
            ] : []),
            ...($booking->proposed_scheduled_for !== null ? [
                'scheduled_for' => $booking->proposed_scheduled_for,
                'proposed_scheduled_for' => null,
            ] : []),
        ]);

        $booking->load(self::RELATIONS);
        $proposer = $booking->price_proposed_by === $booking->customer_id ? $booking->customer : $booking->provider;
        $proposer?->notify(new PriceAgreedNotification($booking, $request->user()));

        return BookingResource::make($booking);
    }

    /**
     * The provider backs out of a job they accepted (before work starts).
     * An open request reopens for other providers; a direct listing booking is
     * declined. Either way the customer is told immediately.
     */
    public function withdraw(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('withdraw', $booking);

        $reason = $request->input('reason');
        // An owner backing out of a tractor job reopens it for other offers.
        if ($booking->isTractorJob()) {
            $this->tractor->ownerWithdrew($booking->load('operator', 'acceptedOffer'), $request->user(), $reason);

            return BookingResource::make($booking->refresh()->load(self::RELATIONS));
        }
        $wasOpenRequest = $booking->listing_id === null;

        DB::transaction(function () use ($booking, $reason, $wasOpenRequest) {
            // Free a reserved asset either way.
            if (! $booking->isOrder()
                && $booking->listing
                && $booking->listing->status === ListingStatus::Busy) {
                $booking->listing->update(['status' => ListingStatus::Available->value]);
            }

            if ($wasOpenRequest) {
                // Reopen for everyone else: drop the provider + any negotiated terms.
                $booking->update([
                    'provider_id' => null,
                    'status' => BookingStatus::Pending->value,
                    'quoted_price' => null,
                    'agreed_price' => null,
                    'price_proposed_by' => null,
                    'price_agreed_at' => null,
                    'proposed_scheduled_for' => null,
                    'cancellation_reason' => $reason,
                ]);
            } else {
                $booking->update([
                    'status' => BookingStatus::Declined->value,
                    'cancellation_reason' => $reason,
                ]);
            }
        });

        $booking->refresh()->load(self::RELATIONS);
        $booking->customer?->notify(new BookingWithdrawnNotification($booking, $wasOpenRequest));

        return BookingResource::make($booking);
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
        if ($booking->isTractorJob()) {
            $booking->load(['customer', 'category']);
            $booking->customer?->notify(new TractorJobNotification('tractor_started', $booking));

            return BookingResource::make($booking->load(self::RELATIONS));
        }

        return BookingResource::make($booking);
    }

    /**
     * The provider confirms their side is done ("mark done"). The job only fully
     * completes — and the escrow releases — once the customer also confirms (see
     * confirmDone). Records any actuals (hectares/hours) at the same time.
     */
    public function complete(CompleteBookingRequest $request, Booking $booking): BookingResource
    {
        $this->authorize('complete', $booking);

        // A tractor job is billed on the hectares actually worked.
        if ($booking->isTractorJob()) {
            $data = $request->validate([
                'actual_hectares' => ['required', 'numeric', 'gt:0', 'max:100000'],
                'completion_notes' => ['nullable', 'string', 'max:2000'],
            ]);
            $booking->update([...$data, 'provider_done_at' => now()]);
            $booking->load(['customer', 'category']);
            $booking->customer?->notify(new TractorJobNotification('tractor_done', $booking, [
                'actual' => rtrim(rtrim(number_format((float) $data['actual_hectares'], 2, '.', ''), '0'), '.'),
            ]));

            return BookingResource::make($booking->refresh()->load(self::RELATIONS));
        }

        $booking->update([
            ...$request->validated(),
            'provider_done_at' => now(),
        ]);

        $this->finalizeIfBothDone($booking);

        return BookingResource::make($booking->refresh()->load(self::RELATIONS));
    }

    /**
     * The customer confirms the job is done. With both sides confirmed, the
     * booking completes and the escrowed payout is released to the provider.
     */
    public function confirmDone(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('confirmDone', $booking);

        $booking->update(['customer_done_at' => now()]);

        $this->finalizeIfBothDone($booking);

        return BookingResource::make($booking->refresh()->load(self::RELATIONS));
    }

    /**
     * Once BOTH sides have confirmed, settle the booking: mark it completed at the
     * pre-agreed price, free/draw-down the listing, and release the escrowed
     * payout to the provider.
     */
    protected function finalizeIfBothDone(Booking $booking): void
    {
        if (! $booking->bothConfirmedDone() || $booking->status === BookingStatus::Completed) {
            return;
        }
        if ($booking->isTractorJob()) {
            $this->tractor->settle($booking);

            return;
        }

        DB::transaction(function () use ($booking) {
            $booking->update([
                'status' => BookingStatus::Completed->value,
                // The bill is what both sides agreed to beforehand.
                'final_price' => $booking->agreed_price ?? $booking->quoted_price,
                'completed_at' => now(),
            ]);

            $this->releaseListing($booking);

            $escrow = $booking->payments()->where('status', PaymentStatus::Held->value)->first();
            if ($escrow) {
                $this->gateway->release($escrow);
            }
        });

        $booking->refresh()->load(self::RELATIONS);
        $booking->customer?->notify(new BookingCompletedNotification($booking));
    }

    public function cancel(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('cancel', $booking);

        // Late cancellation of a committed job costs a fee (% of the agreed
        // price). Pending requests and early cancellations are free.
        $fee = null;
        if ($booking->status !== BookingStatus::Pending && $booking->agreed_price !== null) {
            $deadline = $booking->cancellationDeadline();
            if ($deadline !== null && now()->gt($deadline)) {
                $percent = $booking->isTractorJob()
                    ? (float) config('marketplace.tractor.late_cancel_fee_percent', 15)
                    : (float) config('marketplace.late_cancel_fee_percent', 15);
                $fee = round((float) $booking->agreed_price * $percent / 100, 2);
            }
        }

        $booking->update([
            'status' => BookingStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancellation_reason' => $request->input('reason'),
            'cancellation_fee' => $fee,
        ]);

        if (! $booking->isOrder()
            && $booking->listing
            && $booking->listing->status === ListingStatus::Busy) {
            $booking->listing->update(['status' => ListingStatus::Available->value]);
        }

        // Refund any escrow held for this booking — the buyer gets their money
        // back. A late-cancellation fee (if owed) is settled separately.
        foreach ($booking->payments()->where('status', PaymentStatus::Held->value)->get() as $payment) {
            $this->gateway->refund($payment);
        }

        $booking->load(self::RELATIONS);
        if ($booking->isTractorJob()) {
            // Offers and invites close with it; whoever works it is told.
            $this->tractor->voidPendingTransfers($booking);
            $booking->load('payments');
            $this->tractor->closeLeftovers($booking);
            $this->tractor->notify([$booking->provider, $booking->operator], 'tractor_cancelled', $booking);

            return BookingResource::make($booking);
        }
        if ($booking->provider_id) {
            $booking->provider?->notify(new BookingCancelledNotification($booking));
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

        // A tractor job: the farmer rates the owner and the operator apart;
        // each of them rates the farmer.
        if ($booking->isTractorJob()) {
            $targets = $booking->reviewTargetsFor($user);
            $reviewee = $request->filled('reviewee_id') ? $request->integer('reviewee_id') : ($targets[0]['id'] ?? null);
            $target = collect($targets)->firstWhere('id', $reviewee);
            abort_if($target === null, 422, 'You cannot review this person on this job.');
            $direction = $target['direction'];
        }

        abort_if(
            $booking->reviews()->where('reviewer_id', $user->id)->where('reviewee_id', $reviewee)->exists(),
            422,
            'You have already reviewed this booking.',
        );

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

    protected function ensureConversation(Booking $booking): void
    {
        BookingConversation::ensure($booking);
    }

    /**
     * Notify candidates near an open request who can actually do the work:
     * users owning matching equipment whose home is in range, plus providers
     * already listing the category in range. Only equipment/listing holders for
     * this category hear about it – a drone job never pings a tractor owner.
     */
    protected function notifyNearbyProviders(Booking $booking, float $radiusKm = 100): void
    {
        if ($booking->location_lat === null || $booking->location_lng === null) {
            return;
        }

        $lat = (float) $booking->location_lat;
        $lng = (float) $booking->location_lng;
        $category = $booking->category;
        $haversine = '6371 * acos(cos(radians(?)) * cos(radians(%1$s)) * cos(radians(%2$s) - radians(?)) + sin(radians(?)) * sin(radians(%1$s)))';

        // Providers offering this category: in range, or with no coordinates set
        // (we can't place them, so don't silently exclude them).
        $providerIds = Listing::query()
            ->available()
            // Partner rows carry a null provider and nobody to notify.
            ->native()
            ->where('category_id', $booking->category_id)
            ->where(function ($q) use ($haversine, $lat, $lng, $radiusKm) {
                $q->whereNull('current_lat')
                    ->orWhereRaw(sprintf($haversine, 'current_lat', 'current_lng').' <= ?', [$lat, $lng, $lat, $radiusKm]);
            })
            ->pluck('provider_id');

        // Users who own active equipment able to do this category's work, whose
        // home is in range (or unset). This is the new capability-based reach:
        // only matching-equipment owners are pinged about a job they can take.
        $equipmentUserIds = collect();
        if ($category !== null) {
            $equipmentUserIds = User::query()
                ->whereHas('equipment', function ($q) use ($category) {
                    $q->where('is_active', true);
                    if ($category->type === ListingType::Service) {
                        $q->whereHas('functions', fn ($f) => $f->where('categories.id', $category->id));
                    } else {
                        $q->where('category_id', $category->id);
                    }
                })
                ->where(function ($q) use ($haversine, $lat, $lng, $radiusKm) {
                    $q->whereNull('home_lat')
                        ->orWhereRaw(sprintf($haversine, 'home_lat', 'home_lng').' <= ?', [$lat, $lng, $lat, $radiusKm]);
                })
                ->pluck('id');
        }

        $recipientIds = $providerIds->merge($equipmentUserIds)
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
