<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\OperatorInviteResource;
use App\Models\Booking;
use App\Models\OperatorInvite;
use App\Models\TractorService;
use App\Models\User;
use App\Notifications\TractorJobNotification;
use App\Services\TractorJobLifecycle;
use App\Support\BookingConversation;
use App\Support\TractorAvailability;
use App\Support\TractorMatching;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @group Tractor jobs
 *
 * Hiring the operator for a won job (FLOWS.md "Traktor işi" → Operator): the
 * owner picks a nearby approved operator and invites them at a pay per
 * hectare; the operator accepts or declines. One live invite per job.
 */
class OperatorInviteController extends Controller
{
    /** Statuses in which the job's operator can still change. */
    private const OPEN = [BookingStatus::Accepted, BookingStatus::Scheduled];

    /** Operators the owner can invite, the suggested pay and the live invite. */
    public function candidates(Request $request, Booking $booking): JsonResponse
    {
        $this->ensureOwnerOf($request->user(), $booking);
        $booking->loadMissing('equipment');
        $live = $booking->operatorInvites()->live()->with(['operator', 'booking.category'])->latest('id')->first();

        $operators = $booking->operator_id === null
            ? TractorMatching::operatorsFor($booking)->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'avatar_url' => $u->avatar_url,
                'rating_avg' => (float) $u->rating_avg,
                'rating_count' => (int) $u->rating_count,
                'experience_years' => $u->operatorProfile->experience_years,
                'min_rate_per_ha' => $u->operatorProfile->min_rate_per_ha !== null ? (float) $u->operatorProfile->min_rate_per_ha : null,
                'machine_types' => $u->operatorProfile->machineTypes->pluck('name')->values(),
                'distance_km' => $u->distance_km,
            ])->values()
            : collect();

        $suggested = TractorService::where('category_id', $booking->category_id)->value('operator_rate_per_ha');

        return response()->json([
            'data' => $operators,
            'suggested_rate_per_ha' => $suggested !== null ? (float) $suggested : null,
            'live_invite' => $live ? OperatorInviteResource::make($live) : null,
        ]);
    }

    /**
     * Invite an operator. Inviting yourself (an owner who is also an approved
     * operator) assigns you straight away, unpaid: the job is all yours.
     */
    public function store(Request $request, Booking $booking): JsonResponse
    {
        $owner = $request->user();
        $this->ensureOwnerOf($owner, $booking);
        abort_unless($owner->isApprovedOwner(), 403, __('messages.owner_not_approved'));
        $this->ensureOperatorOpen($booking);

        $data = $request->validate([
            'operator_id' => ['required', 'integer'],
            'rate_per_ha' => ['required_unless:operator_id,'.$owner->id, 'nullable', 'numeric', 'gt:0'],
        ]);

        if ((int) $data['operator_id'] === $owner->id) {
            abort_unless($owner->isApprovedOperator(), 403, __('messages.operator_not_approved'));
            $this->assign($booking, $owner, 0);
            $booking->operatorInvites()->live()->update(['status' => OperatorInvite::CANCELLED, 'responded_at' => now()]);

            return response()->json(['data' => null, 'assigned' => true]);
        }

        if ((float) $data['rate_per_ha'] > (float) $booking->price_per_ha) {
            throw ValidationException::withMessages(['rate_per_ha' => [__('messages.operator_rate_too_high')]]);
        }
        if ($booking->operatorInvites()->live()->exists()) {
            throw ValidationException::withMessages(['operator_id' => [__('messages.tractor_invite_exists')]]);
        }
        $booking->loadMissing('equipment');
        $operator = TractorMatching::operatorsFor($booking)->firstWhere('id', (int) $data['operator_id']);
        if (! $operator) {
            throw ValidationException::withMessages(['operator_id' => [__('messages.operator_not_eligible')]]);
        }

        $invite = $booking->operatorInvites()->create([
            'owner_id' => $owner->id,
            'operator_id' => $operator->id,
            'rate_per_ha' => $data['rate_per_ha'],
            'status' => OperatorInvite::PENDING,
            'expires_at' => now()->addHours((int) config('marketplace.tractor.invite_ttl_hours')),
        ]);
        $invite->load(['operator', 'owner', 'booking.category', 'booking.farm', 'booking.equipment']);

        $operator->notify(new TractorJobNotification('tractor_operator_invited', $booking, [
            'rate' => $this->money($invite->rate_per_ha),
            'total' => $this->money($invite->total()),
            'dates' => $this->dates($booking),
        ]));

        return OperatorInviteResource::make($invite)->response()->setStatusCode(201);
    }

    /** My invites as an operator: live ones first, then the last month's. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $invites = OperatorInvite::query()
            ->where('operator_id', $user->id)
            ->where(fn ($q) => $q->where('status', OperatorInvite::PENDING)->orWhere('updated_at', '>=', now()->subDays(30)))
            ->with(['owner', 'booking.category', 'booking.farm', 'booking.equipment'])
            ->latest('id')
            ->limit(50)
            ->get()
            ->sortByDesc(fn (OperatorInvite $i) => $i->isLive())
            ->values();

        // How far each job is from the operator's home.
        $home = $user->operatorProfile;
        if ($home?->home_lat !== null) {
            $invites->each(function (OperatorInvite $i) use ($home) {
                $b = $i->booking;
                if ($b->location_lat !== null) {
                    $i->setAttribute('distance_km', round(TractorMatching::distanceKm((float) $home->home_lat, (float) $home->home_lng, (float) $b->location_lat, (float) $b->location_lng), 1));
                }
            });
        }

        return OperatorInviteResource::collection($invites);
    }

    /** The operator takes the job: they're now on its days, at the invite's pay. */
    public function accept(Request $request, OperatorInvite $invite): OperatorInviteResource
    {
        $user = $request->user();
        abort_unless($invite->operator_id === $user->id, 403);
        abort_unless($user->isApprovedOperator(), 403, __('messages.operator_not_approved'));

        DB::transaction(function () use ($invite, $user) {
            $job = Booking::whereKey($invite->booking_id)->lockForUpdate()->firstOrFail();
            $invite->refresh();
            if (! $invite->isLive()) {
                throw ValidationException::withMessages(['invite' => [__('messages.tractor_invite_unavailable')]]);
            }
            if (! in_array($job->status, self::OPEN, true) || $job->operator_id !== null) {
                throw ValidationException::withMessages(['invite' => [__('messages.tractor_operator_set')]]);
            }
            if (! TractorAvailability::operatorFree($user->id, $job->start_date, $job->end_date, $job->id)) {
                throw ValidationException::withMessages(['code' => ['operator_busy'], 'invite' => [__('messages.operator_busy')]]);
            }
            $this->assign($job, $user, (float) $invite->rate_per_ha);
            $invite->update(['status' => OperatorInvite::ACCEPTED, 'responded_at' => now()]);
        });

        $job = $invite->booking()->with('category')->first();
        $job->provider?->notify(new TractorJobNotification('tractor_operator_accepted', $job, ['operator' => $user->name]));
        $job->customer?->notify(new TractorJobNotification('tractor_operator_assigned', $job));

        return OperatorInviteResource::make($invite->fresh(['owner', 'operator', 'booking.category', 'booking.farm', 'booking.equipment']));
    }

    public function decline(Request $request, OperatorInvite $invite): OperatorInviteResource
    {
        abort_unless($invite->operator_id === $request->user()->id, 403);
        $this->respond($invite, OperatorInvite::DECLINED);
        $invite->owner?->notify(new TractorJobNotification('tractor_operator_declined', $invite->booking->load('category')));

        return OperatorInviteResource::make($invite->fresh(['owner', 'booking.category', 'booking.farm', 'booking.equipment']));
    }

    /** The owner takes the invite back (to ask someone else). */
    public function cancel(Request $request, OperatorInvite $invite): OperatorInviteResource
    {
        abort_unless($invite->owner_id === $request->user()->id, 403);
        $this->respond($invite, OperatorInvite::CANCELLED);
        $invite->operator?->notify(new TractorJobNotification('tractor_invite_cancelled', $invite->booking->load('category')));

        return OperatorInviteResource::make($invite->fresh(['operator', 'booking.category', 'booking.farm', 'booking.equipment']));
    }

    /** The operator steps off before the work starts; the owner finds another. */
    public function withdraw(Request $request, Booking $booking): JsonResponse
    {
        $user = $request->user();
        abort_unless($booking->isTractorJob(), 404);
        abort_unless($booking->operator_id === $user->id, 403);
        $this->ensureOperatorOpen($booking, allowAssigned: true);

        app(TractorJobLifecycle::class)->strikeIfLate($user, $booking);
        $booking->update(['operator_id' => null, 'operator_rate_per_ha' => null, 'operator_assigned_at' => null]);
        BookingConversation::syncParticipants($booking);
        if ($booking->provider_id !== $user->id) {
            $booking->provider?->notify(new TractorJobNotification('tractor_operator_withdrew', $booking->load('category')));
        }

        return response()->json(['ok' => true]);
    }

    // ---------------------------------------------------------------- helpers

    private function assign(Booking $job, User $operator, float $rate): void
    {
        $job->update([
            'operator_id' => $operator->id,
            'operator_rate_per_ha' => $rate,
            'operator_assigned_at' => now(),
        ]);
        // The operator joins the job's chat with the farmer and the owner.
        BookingConversation::syncParticipants($job);
    }

    private function respond(OperatorInvite $invite, string $status): void
    {
        if (! $invite->isLive()) {
            throw ValidationException::withMessages(['invite' => [__('messages.tractor_invite_unavailable')]]);
        }
        $invite->update(['status' => $status, 'responded_at' => now()]);
    }

    private function ensureOwnerOf(User $user, Booking $booking): void
    {
        abort_unless($booking->isTractorJob(), 404);
        abort_unless($booking->provider_id === $user->id, 403);
    }

    private function ensureOperatorOpen(Booking $job, bool $allowAssigned = false): void
    {
        if (! in_array($job->status, self::OPEN, true) || $job->start_date?->isPast() && ! $job->start_date->isToday()) {
            throw ValidationException::withMessages(['operator_id' => [__('messages.tractor_operator_locked')]]);
        }
        if (! $allowAssigned && $job->operator_id !== null) {
            throw ValidationException::withMessages(['operator_id' => [__('messages.tractor_operator_set')]]);
        }
    }

    private function money(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    }

    private function dates(Booking $job): string
    {
        $f = fn (?Carbon $d) => $d?->format('d.m.Y') ?? '';
        $s = $f($job->start_date);
        $e = $f($job->end_date);

        return $s === $e ? $s : "{$s}–{$e}";
    }
}
