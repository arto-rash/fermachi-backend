<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Http\Resources\JobOfferResource;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\JobOffer;
use App\Models\TractorService;
use App\Models\User;
use App\Notifications\TractorJobNotification;
use App\Support\BookingConversation;
use App\Support\TractorAvailability;
use App\Support\TractorMatching;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * @group Tractor jobs
 *
 * Year-ahead tractor work (FLOWS.md "Traktor işi"): a farmer posts a job at
 * the work's typical price, every tractor owner sees it, and the first one in
 * reach to take it gets it and drives it. Escrow and the work follow on the
 * same booking. Offers (owners bidding, the farmer picking) are switched off
 * since 21 Oct 2026; their routes are tagged `OFFERS (disabled)`.
 */
class TractorJobController extends Controller
{
    private const TZ = 'Asia/Baku';

    /** Post a job: one work, one farm or pin, hectares, a date window. */
    public function store(Request $request): JsonResponse
    {
        abort_unless(config('marketplace.tractor.enabled'), 403, __('messages.tractor_disabled'));
        $cfg = config('marketplace.tractor');
        $today = CarbonImmutable::now(self::TZ)->startOfDay();

        $data = $request->validate([
            'category_id' => ['required', 'integer', 'exists:tractor_services,category_id'],
            'farm_id' => ['nullable', 'integer'],
            'location_lat' => ['required_without:farm_id', 'nullable', 'numeric', 'between:-90,90'],
            'location_lng' => ['required_without:farm_id', 'nullable', 'numeric', 'between:-180,180'],
            'location_address' => ['nullable', 'string', 'max:255'],
            // The field drawn on the map for a place that isn't a saved farm.
            'location_boundary' => ['nullable', 'array'],
            'location_boundary.type' => ['required_with:location_boundary', 'in:Polygon'],
            'location_boundary.coordinates' => ['required_with:location_boundary', 'array', 'size:1'],
            'location_boundary.coordinates.0' => ['required_with:location_boundary', 'array', 'min:4', 'max:500'],
            'location_boundary.coordinates.0.*' => ['array', 'size:2'],
            'location_boundary.coordinates.0.*.*' => ['numeric', 'between:-180,180'],
            'hectares' => ['nullable', 'numeric', 'min:'.$cfg['min_hectares'], 'max:100000'],
            'window_start' => ['required', 'date', 'after_or_equal:'.$today->toDateString(), 'before_or_equal:'.$today->addMonths($cfg['max_months_ahead'])->toDateString()],
            'window_end' => ['required', 'date', 'after_or_equal:window_start'],
            'price_min_per_ha' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'price_max_per_ha' => ['nullable', 'numeric', 'min:0', 'max:100000', 'gte:price_min_per_ha'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $start = CarbonImmutable::parse($data['window_start'], self::TZ);
        $end = CarbonImmutable::parse($data['window_end'], self::TZ);
        if ($start->diffInDays($end) + 1 > $cfg['max_window_days']) {
            throw ValidationException::withMessages(['window_end' => [__('messages.tractor_window_too_long', ['days' => $cfg['max_window_days']])]]);
        }

        $farm = null;
        if (! empty($data['farm_id'])) {
            $farm = Farm::where('user_id', $request->user()->id)->find($data['farm_id']);
            if (! $farm) {
                throw ValidationException::withMessages(['farm_id' => [__('validation.exists', ['attribute' => 'farm'])]]);
            }
        }
        $hectares = $data['hectares'] ?? ($farm?->size_hectares !== null ? (float) $farm->size_hectares : null);
        if ($hectares === null || $hectares < $cfg['min_hectares']) {
            throw ValidationException::withMessages(['hectares' => [__('validation.required', ['attribute' => 'hectares'])]]);
        }

        $job = Booking::create([
            'kind' => BookingKind::TractorJob->value,
            'status' => BookingStatus::Pending->value,
            'customer_id' => $request->user()->id,
            'category_id' => $data['category_id'],
            'farm_id' => $farm?->id,
            'location_lat' => $farm?->latitude ?? $data['location_lat'],
            'location_lng' => $farm?->longitude ?? $data['location_lng'],
            'location_address' => $data['location_address'] ?? $farm?->address ?? $farm?->name,
            // A farm job shows the farm's own boundary (via the farm).
            'location_boundary' => $farm ? null : ($data['location_boundary'] ?? null),
            'estimated_hectares' => $hectares,
            'window_start' => $start->toDateString(),
            'window_end' => $end->toDateString(),
            'price_min_per_ha' => $data['price_min_per_ha'] ?? null,
            'price_max_per_ha' => $data['price_max_per_ha'] ?? null,
            // The price the farmer saw on the send button; the taker works for it.
            'offered_price_per_ha' => TractorService::where('category_id', $data['category_id'])->value('reference_price_per_ha'),
            // Open through its window; tractor-jobs:sweep closes it after.
            'scheduled_for' => $start->setTime(0, 0)->utc(),
            'notes' => $data['notes'] ?? null,
            'currency' => 'AZN',
        ]);

        $owners = TractorMatching::ownersFor($job->load('category'));
        if ($owners->isNotEmpty()) {
            Notification::send($owners, new TractorJobNotification('tractor_job_nearby', $job));
        }

        return BookingResource::make($this->loadJob($job, $request->user()))->response()->setStatusCode(201);
    }

    /**
     * Every open job (not my own), for the tractor side, near or far. Each
     * says whether I can take it (`can_take`, with the tractors that fit) or
     * why not (`cannot_take_reason`: not_approved, no_tractor,
     * tractor_pending, too_far, work_not_done). Takeable first, then nearest. `meta.missed_works`: the
     * works of jobs in a tractor's reach that none of mine does.
     */
    public function nearby(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user->isTractorSide(), 403, __('messages.owner_not_approved'));
        $request->validate([
            'category_id' => ['nullable', 'integer'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);

        $open = Booking::query()
            ->where('kind', BookingKind::TractorJob->value)
            ->where('status', BookingStatus::Pending->value)
            ->where('customer_id', '!=', $user->id)
            ->whereDate('window_end', '>=', now(self::TZ)->toDateString())
            ->when($request->filled('category_id'), fn ($q) => $q->whereIn('category_id', Category::subtreeIds($request->integer('category_id'))))
            ->when($request->filled('month'), function ($q) use ($request) {
                $m = CarbonImmutable::createFromFormat('Y-m', $request->string('month')->toString(), self::TZ)->startOfMonth();
                $q->whereDate('window_start', '<=', $m->endOfMonth()->toDateString())->whereDate('window_end', '>=', $m->toDateString());
            })
            ->with(['category', 'customer', 'farm'])
            ->orderBy('window_start')
            ->limit(500)
            ->get();
        $tractors = TractorMatching::baseTractors($user);
        $unapproved = $tractors->isEmpty() && TractorMatching::hasUnapprovedTractor($user);
        $open->each(fn (Booking $job) => TractorMatching::describeForTaker($job, $user, $tractors, $unapproved));

        $sorted = $open->sortBy(fn (Booking $job) => [$job->can_take ? 0 : 1, $job->distance_km ?? INF])->values();

        return BookingResource::collection($sorted)->additional(['meta' => [
            'missed_works' => TractorMatching::missedWorks($open->where('cannot_take_reason', 'work_not_done'), $user),
        ]]);
    }

    /**
     * Take a job: first come, first served. In one locked transaction the job
     * must still be open and a tractor of mine must fit it and be free for the
     * days the area needs, starting inside the window (the run may end after
     * it). The job takes the farmer's price and I drive it, so the next step
     * is the farmer's payment. With a company's tractor (Şirkət operatorları)
     * the company is the provider and gets the money; I'm its driver, paid
     * nothing through the job, and must be free on those days.
     */
    public function take(Request $request, Booking $booking): BookingResource
    {
        $this->ensureJob($booking);
        $user = $request->user();
        abort_unless($user->isApprovedOwner(), 403, __('messages.owner_not_approved'));
        abort_if($booking->customer_id === $user->id, 403);
        $data = $request->validate(['equipment_id' => ['nullable', 'integer']]);

        $taken = DB::transaction(function () use ($booking, $user, $data) {
            $job = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if ($job->status !== BookingStatus::Pending) {
                abort(409, __('messages.tractor_job_taken'));
            }
            $this->ensureOpen($job);

            $fits = TractorMatching::tractorsFor($job, $user);
            $tractor = ! empty($data['equipment_id']) ? $fits->firstWhere('id', (int) $data['equipment_id']) : $fits->first();
            if (! $tractor) {
                throw ValidationException::withMessages(['equipment_id' => [__('messages.tractor_not_capable')]]);
            }
            Equipment::whereKey($tractor->id)->lockForUpdate()->first();

            $price = $job->offered_price_per_ha
                ?? TractorService::where('category_id', $job->category_id)->value('reference_price_per_ha')
                ?? $tractor->rate;
            if ($price === null) {
                throw ValidationException::withMessages(['equipment_id' => [__('messages.tractor_no_price')]]);
            }

            // The first free run that starts inside the window and lasts the
            // days the area needs.
            $today = CarbonImmutable::now(self::TZ)->startOfDay();
            $from = CarbonImmutable::parse($job->window_start->toDateString(), self::TZ)->max($today);
            $needed = TractorMatching::daysNeeded((float) $job->estimated_hectares, $tractor->ha_per_day);
            $to = CarbonImmutable::parse($job->window_end->toDateString(), self::TZ)->addDays($needed - 1);
            $busy = TractorAvailability::tractorDays($tractor->id, $from, $to)['busy'];
            // A company's driver must be free those days too.
            $crew = $tractor->user_id !== $user->id;
            $driving = $crew ? TractorAvailability::operatorBusy($user->id, $from, $to) : [];
            [$start, $end] = TractorMatching::firstFreeRun($from, $to, [...$busy, ...$driving], $needed);
            if ($start === null || $start > $job->window_end->toDateString()
                || CarbonImmutable::parse($start)->diffInDays(CarbonImmutable::parse($end)) + 1 < $needed) {
                throw $driving !== []
                    ? ValidationException::withMessages(['code' => ['operator_busy'], 'equipment_id' => [__('messages.tractor_operator_busy')]])
                    : ValidationException::withMessages(['code' => ['tractor_busy'], 'equipment_id' => [__('messages.tractor_busy')]]);
            }

            $startDay = CarbonImmutable::parse($start, self::TZ);
            $due = $startDay->subDays((int) config('marketplace.tractor.funding_lead_days'));
            // Starting within the lead time: pay within half a day of taking.
            if ($due->lessThan(now()->addHours(12))) {
                $due = CarbonImmutable::now()->addHours(12);
            }
            $job->update([
                'status' => BookingStatus::Accepted->value,
                'provider_id' => $tractor->user_id,
                'equipment_id' => $tractor->id,
                'price_per_ha' => $price,
                'start_date' => $start,
                'end_date' => $end,
                'agreed_price' => round((float) $job->estimated_hectares * (float) $price, 2),
                'price_agreed_at' => now(),
                'scheduled_for' => $startDay->setTime(8, 0)->utc(),
                'funding_due_at' => $due->utc(),
                // The taker drives (no separate driver step); a company's
                // driver gets nothing through the job, the company gets it all.
                'operator_id' => $user->id,
                'operator_rate_per_ha' => 0,
                'operator_assigned_at' => now(),
            ]);

            return $job;
        });

        BookingConversation::ensure($taken);
        $taken->load('customer', 'provider', 'category');
        $taken->customer?->notify(new TractorJobNotification('tractor_job_taken', $taken, ['name' => $user->name]));
        if ($taken->provider_id !== $user->id) {
            $taken->provider?->notify(new TractorJobNotification('tractor_job_taken_by_crew', $taken, ['name' => $user->name]));
        }

        return BookingResource::make($this->loadJob($taken, $user));
    }

    /** The farmer sees every offer; an owner sees their own. */
    public function offers(Request $request, Booking $booking): AnonymousResourceCollection
    {
        $this->ensureJob($booking);
        $user = $request->user();
        $query = $booking->offers()->with(['provider', 'equipment', 'booking'])->latest('id');
        if ($booking->customer_id !== $user->id && ! $user->isAdmin()) {
            $query->where('provider_id', $user->id);
        }

        return JobOfferResource::collection($query->get());
    }

    public function storeOffer(Request $request, Booking $booking): JsonResponse
    {
        $this->ensureJob($booking);
        $user = $request->user();
        abort_unless($user->isApprovedOwner(), 403, __('messages.owner_not_approved'));
        abort_if($booking->customer_id === $user->id, 403);
        $this->ensureOpen($booking);
        if ($booking->offers()->pending()->where('provider_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['offer' => [__('messages.tractor_offer_exists')]]);
        }

        $data = $this->validateOffer($request, $booking, $user);
        $offer = $booking->offers()->create($data + ['provider_id' => $user->id, 'status' => JobOffer::PENDING]);

        $booking->customer?->notify(new TractorJobNotification('tractor_offer_received', $booking, ['price' => $this->money($offer->price_per_ha)]));

        return JobOfferResource::make($offer->load(['provider', 'equipment', 'booking']))->response()->setStatusCode(201);
    }

    /** Change a pending offer (price, days, tractor, note). */
    public function updateOffer(Request $request, JobOffer $offer): JobOfferResource
    {
        abort_unless($offer->provider_id === $request->user()->id && $offer->status === JobOffer::PENDING, 403);
        $this->ensureOpen($offer->booking);
        $offer->update($this->validateOffer($request, $offer->booking, $request->user()));

        return JobOfferResource::make($offer->load(['provider', 'equipment', 'booking']));
    }

    public function withdrawOffer(Request $request, JobOffer $offer): JobOfferResource
    {
        abort_unless($offer->provider_id === $request->user()->id && $offer->status === JobOffer::PENDING, 403);
        $offer->update(['status' => JobOffer::WITHDRAWN, 'responded_at' => now()]);

        return JobOfferResource::make($offer->load(['provider', 'equipment', 'booking']));
    }

    /**
     * The farmer takes an offer. One locked transaction: the tractor must
     * still be free, the job takes the offer's terms, every other offer is
     * declined, and the farmer and owner get a chat.
     */
    public function acceptOffer(Request $request, JobOffer $offer): BookingResource
    {
        $job = $offer->booking;
        $this->ensureJob($job);
        abort_unless($job->customer_id === $request->user()->id, 403);

        $declined = DB::transaction(function () use ($offer) {
            $job = Booking::whereKey($offer->booking_id)->lockForUpdate()->firstOrFail();
            Equipment::whereKey($offer->equipment_id)->lockForUpdate()->first();
            $offer->refresh();
            if ($job->status !== BookingStatus::Pending || $offer->status !== JobOffer::PENDING) {
                throw ValidationException::withMessages(['offer' => [__('messages.tractor_offer_unavailable')]]);
            }
            if (! TractorAvailability::tractorFree($offer->equipment_id, $offer->start_date, $offer->end_date)) {
                throw ValidationException::withMessages(['code' => ['tractor_busy'], 'offer' => [__('messages.tractor_busy')]]);
            }

            $start = CarbonImmutable::parse($offer->start_date->toDateString(), self::TZ);
            $leadDays = (int) config('marketplace.tractor.funding_lead_days');
            $due = $start->subDays($leadDays);
            // Starting within the lead time: pay within half a day of accepting.
            if ($due->lessThan(now()->addHours(12))) {
                $due = CarbonImmutable::now()->addHours(12);
            }
            $job->update([
                'status' => BookingStatus::Accepted->value,
                'provider_id' => $offer->provider_id,
                'accepted_offer_id' => $offer->id,
                'equipment_id' => $offer->equipment_id,
                'price_per_ha' => $offer->price_per_ha,
                'start_date' => $offer->start_date,
                'end_date' => $offer->end_date,
                'agreed_price' => round((float) $job->estimated_hectares * (float) $offer->price_per_ha, 2),
                'price_agreed_at' => now(),
                'scheduled_for' => $start->setTime(8, 0)->utc(),
                'funding_due_at' => $due->utc(),
                'operator_id' => $offer->self_operated ? $offer->provider_id : null,
                'operator_rate_per_ha' => $offer->self_operated ? 0 : null,
                'operator_assigned_at' => $offer->self_operated ? now() : null,
            ]);
            $offer->update(['status' => JobOffer::ACCEPTED, 'responded_at' => now()]);

            $others = $job->offers()->pending()->whereKeyNot($offer->id)->get();
            $job->offers()->pending()->whereKeyNot($offer->id)->update(['status' => JobOffer::DECLINED, 'responded_at' => now()]);

            return $others;
        });

        $job->refresh();
        BookingConversation::ensure($job);
        $job->provider?->notify(new TractorJobNotification($job->operator_id === $job->provider_id ? 'tractor_offer_accepted_self' : 'tractor_offer_accepted', $job));
        $losers = User::whereIn('id', $declined->pluck('provider_id')->unique())->get();
        if ($losers->isNotEmpty()) {
            Notification::send($losers, new TractorJobNotification('tractor_offer_declined', $job));
        }

        return BookingResource::make($this->loadJob($job, $request->user()));
    }

    /**
     * Either side proposes new days inside the window (weather, delays). The
     * other agrees; nothing moves until they do.
     */
    public function proposeDates(Request $request, Booking $booking): BookingResource
    {
        $this->ensureJob($booking);
        $user = $request->user();
        abort_unless(in_array($user->id, [$booking->customer_id, $booking->provider_id], true), 403);
        abort_unless(in_array($booking->status, [BookingStatus::Accepted, BookingStatus::Scheduled], true), 422, __('messages.tractor_dates_locked'));

        $data = $request->validate([
            'start_date' => ['required', 'date', 'after_or_equal:'.$booking->window_start->toDateString(), 'before_or_equal:'.$booking->window_end->toDateString(), 'after_or_equal:today'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date', 'before_or_equal:'.$booking->window_end->toDateString()],
        ]);
        $booking->update([
            'proposed_start_date' => $data['start_date'],
            'proposed_end_date' => $data['end_date'],
            'dates_proposed_by' => $user->id,
        ]);
        $other = $user->id === $booking->customer_id ? $booking->provider : $booking->customer;
        $other?->notify(new TractorJobNotification('tractor_dates_proposed', $booking, ['dates' => $this->dates($data['start_date'], $data['end_date'])]));

        return BookingResource::make($this->loadJob($booking, $user));
    }

    public function agreeDates(Request $request, Booking $booking): BookingResource
    {
        $this->ensureJob($booking);
        $user = $request->user();
        abort_unless(
            $booking->proposed_start_date !== null
            && in_array($user->id, [$booking->customer_id, $booking->provider_id], true)
            && $booking->dates_proposed_by !== $user->id,
            403,
        );

        DB::transaction(function () use ($booking) {
            $job = Booking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            $start = $job->proposed_start_date;
            $end = $job->proposed_end_date;
            if ($job->equipment_id && ! TractorAvailability::tractorFree($job->equipment_id, $start, $end, $job->id)) {
                throw ValidationException::withMessages(['code' => ['tractor_busy'], 'start_date' => [__('messages.tractor_busy')]]);
            }
            if ($job->operator_id && ! TractorAvailability::operatorFree($job->operator_id, $start, $end, $job->id)) {
                throw ValidationException::withMessages(['code' => ['operator_busy'], 'start_date' => [__('messages.operator_busy')]]);
            }
            $s = CarbonImmutable::parse($start->toDateString(), self::TZ);
            $job->update([
                'start_date' => $start,
                'end_date' => $end,
                'scheduled_for' => $s->setTime(8, 0)->utc(),
                'funding_due_at' => $job->isFundedTractorJob() ? $job->funding_due_at : $s->subDays((int) config('marketplace.tractor.funding_lead_days'))->utc(),
                'proposed_start_date' => null,
                'proposed_end_date' => null,
                'dates_proposed_by' => null,
            ]);
        });
        $booking->refresh();
        $dates = $this->dates($booking->start_date->toDateString(), $booking->end_date->toDateString());
        foreach (array_filter([$booking->customer, $booking->provider, $booking->operator]) as $u) {
            if ($u->id !== $user->id) {
                $u->notify(new TractorJobNotification('tractor_dates_agreed', $booking, ['dates' => $dates]));
            }
        }

        return BookingResource::make($this->loadJob($booking, $user));
    }

    // ---- helpers ------------------------------------------------------------

    /** @return array<string, mixed> */
    private function validateOffer(Request $request, Booking $job, User $user): array
    {
        $data = $request->validate([
            'equipment_id' => ['required', 'integer'],
            'price_per_ha' => ['required', 'numeric', 'min:1', 'max:100000'],
            'start_date' => ['required', 'date', 'after_or_equal:'.$job->window_start->toDateString(), 'before_or_equal:'.$job->window_end->toDateString(), 'after_or_equal:today'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date', 'before_or_equal:'.$job->window_end->toDateString()],
            'self_operated' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $capable = TractorMatching::tractorsFor($job, $user)->firstWhere('id', (int) $data['equipment_id']);
        if (! $capable) {
            throw ValidationException::withMessages(['equipment_id' => [__('messages.tractor_not_capable')]]);
        }
        $start = CarbonImmutable::parse($data['start_date']);
        $end = CarbonImmutable::parse($data['end_date']);
        if (! TractorAvailability::tractorFree((int) $data['equipment_id'], $start, $end)) {
            throw ValidationException::withMessages(['code' => ['tractor_busy'], 'start_date' => [__('messages.tractor_busy')]]);
        }
        // An owner who drives their own tractor offers that way by default.
        // Driving it yourself needs an approved operator side; asking for it
        // without one is an error, not a silent switch to "find a driver".
        $self = array_key_exists('self_operated', $data)
            ? (bool) $data['self_operated']
            : (bool) $user->ownerProfile?->drives_self && $user->isApprovedOperator();
        if ($self && ! $user->isApprovedOperator()) {
            throw ValidationException::withMessages(['self_operated' => [__('messages.operator_not_approved')]]);
        }
        $data['self_operated'] = $self;

        return $data;
    }

    private function ensureJob(Booking $booking): void
    {
        abort_unless($booking->isTractorJob(), 404);
    }

    private function ensureOpen(Booking $job): void
    {
        if ($job->status !== BookingStatus::Pending || $job->window_end->isPast() && ! $job->window_end->isToday()) {
            throw ValidationException::withMessages(['offer' => [__('messages.tractor_job_closed')]]);
        }
    }

    private function loadJob(Booking $job, User $viewer): Booking
    {
        $job->load(['category', 'customer', 'provider', 'farm', 'equipment', 'operator', 'payments'])
            ->loadCount(['offers' => fn ($o) => $o->where('status', JobOffer::PENDING)]);

        return $job;
    }

    private function money(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    }

    /** "09.11.2026–10.11.2026", the date style the other notifications use. */
    private function dates(string $start, string $end): string
    {
        $f = fn (string $d) => Carbon::parse($d)->format('d.m.Y');

        return $start === $end ? $f($start) : $f($start).'–'.$f($end);
    }
}
