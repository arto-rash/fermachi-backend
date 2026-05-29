<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingStatus;
use App\Enums\TractorStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AcceptBookingRequest;
use App\Http\Requests\CompleteBookingRequest;
use App\Http\Requests\StoreBookingRequest;
use App\Http\Requests\StoreReviewRequest;
use App\Http\Resources\BookingResource;
use App\Http\Resources\ReviewResource;
use App\Models\Booking;
use App\Models\Conversation;
use App\Models\Tractor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

/**
 * @group Bookings
 */
class BookingController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        $query = Booking::query()
            ->with(['farmer', 'owner', 'operator', 'farm', 'service', 'tractor'])
            ->forUser($user);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($role = $request->string('role')->toString()) {
            // restrict by role-specific column
            match ($role) {
                'farmer' => $query->where('farmer_id', $user->id),
                'owner' => $query->where('owner_id', $user->id),
                'operator' => $query->where('operator_id', $user->id),
                default => null,
            };
        }

        return BookingResource::collection($query->latest()->paginate(20));
    }

    public function store(StoreBookingRequest $request): JsonResponse
    {
        $data = $request->validated();
        $tractorId = $data['tractor_id'] ?? null;
        $ownerId = null;
        if ($tractorId) {
            $ownerId = Tractor::whereKey($tractorId)->value('owner_id');
        }

        $booking = Booking::create([
            ...$data,
            'farmer_id' => $request->user()->id,
            'owner_id' => $ownerId,
            'status' => BookingStatus::Pending->value,
            'quoted_price' => $data['estimated_hectares'] ?? null
                ? $this->estimatePrice($data)
                : null,
        ]);

        return BookingResource::make(
            $booking->load(['farmer', 'owner', 'farm', 'service', 'tractor'])
        )->response()->setStatusCode(201);
    }

    public function show(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('view', $booking);

        return BookingResource::make(
            $booking->load(['farmer', 'owner', 'operator', 'farm', 'service', 'tractor'])
        );
    }

    public function accept(AcceptBookingRequest $request, Booking $booking): BookingResource
    {
        $this->authorize('accept', $booking);

        $data = $request->validated();
        $tractor = Tractor::with('operator')->findOrFail($data['tractor_id']);

        abort_if(
            $tractor->owner_id !== $request->user()->id && ! $request->user()->isAdmin(),
            403,
            'You can only assign tractors you own.'
        );

        DB::transaction(function () use ($booking, $tractor, $data, $request) {
            $booking->update([
                'tractor_id' => $tractor->id,
                'owner_id' => $tractor->owner_id,
                'operator_id' => $data['operator_id'] ?? $tractor->operator_id,
                'status' => BookingStatus::Accepted->value,
                'quoted_price' => $data['quoted_price'] ?? $booking->quoted_price,
                'scheduled_for' => $data['scheduled_for'] ?? $booking->scheduled_for,
            ]);

            $tractor->update(['status' => TractorStatus::Busy->value]);

            $this->ensureConversation($booking, $request->user()->id);
        });

        return BookingResource::make(
            $booking->fresh()->load(['farmer', 'owner', 'operator', 'farm', 'service', 'tractor'])
        );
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

            if ($booking->tractor) {
                $booking->tractor->update(['status' => TractorStatus::Available->value]);
            }
        });

        return BookingResource::make($booking->fresh());
    }

    public function cancel(Request $request, Booking $booking): BookingResource
    {
        $this->authorize('cancel', $booking);

        $booking->update([
            'status' => BookingStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancellation_reason' => $request->input('reason'),
        ]);

        if ($booking->tractor && $booking->tractor->status === TractorStatus::Busy) {
            $booking->tractor->update(['status' => TractorStatus::Available->value]);
        }

        return BookingResource::make($booking);
    }

    public function review(StoreReviewRequest $request, Booking $booking): JsonResponse
    {
        $this->authorize('review', $booking);

        $user = $request->user();
        $isFarmer = $user->id === $booking->farmer_id;
        $reviewee = $isFarmer ? $booking->owner_id : $booking->farmer_id;
        $direction = $isFarmer ? 'farmer_to_owner' : 'owner_to_farmer';

        abort_if($reviewee === null, 422, 'Booking has no counterparty to review.');

        $review = $booking->reviews()->create([
            'reviewer_id' => $user->id,
            'reviewee_id' => $reviewee,
            'tractor_id' => $isFarmer ? $booking->tractor_id : null,
            'rating' => $request->integer('rating'),
            'comment' => $request->input('comment'),
            'direction' => $direction,
        ]);

        $this->recalculateRatings($reviewee, $isFarmer ? $booking->tractor_id : null);

        return ReviewResource::make($review->load(['reviewer', 'reviewee']))
            ->response()
            ->setStatusCode(201);
    }

    protected function ensureConversation(Booking $booking, int $owningUserId): void
    {
        $conversation = $booking->conversation ?: Conversation::create([
            'booking_id' => $booking->id,
            'subject' => 'Booking '.$booking->reference,
            'last_message_at' => now(),
        ]);

        $userIds = array_filter([$booking->farmer_id, $booking->owner_id, $booking->operator_id, $owningUserId]);
        $conversation->participants()->syncWithoutDetaching($userIds);
    }

    protected function estimatePrice(array $data): ?float
    {
        // Naive baseline: hectares * fallback rate. Real pricing belongs in a Pricing service.
        $hectares = (float) ($data['estimated_hectares'] ?? 0);

        return $hectares > 0 ? round($hectares * 40, 2) : null;
    }

    protected function recalculateRatings(?int $userId, ?int $tractorId): void
    {
        if ($userId) {
            $stats = DB::table('reviews')->where('reviewee_id', $userId)
                ->selectRaw('AVG(rating) as avg, COUNT(*) as cnt')->first();

            DB::table('users')->where('id', $userId)->update([
                'rating_avg' => round((float) ($stats->avg ?? 0), 2),
                'rating_count' => (int) ($stats->cnt ?? 0),
            ]);
        }

        if ($tractorId) {
            $stats = DB::table('reviews')->where('tractor_id', $tractorId)
                ->selectRaw('AVG(rating) as avg, COUNT(*) as cnt')->first();

            DB::table('tractors')->where('id', $tractorId)->update([
                'rating_avg' => round((float) ($stats->avg ?? 0), 2),
                'rating_count' => (int) ($stats->cnt ?? 0),
            ]);
        }
    }
}
