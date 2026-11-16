<?php

namespace App\Actions\TractorJobs;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Farm;
use App\Models\TractorService;
use App\Models\User;
use App\Notifications\TractorJobNotification;
use App\Support\TractorMatching;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A farmer orders tractor work (FLOWS.md "Traktor işi"). One path for the
 * order form and Köməkçi: `validate()` alone checks an order without placing
 * it (the assistant's draft card), `handle()` places it.
 */
class CreateTractorJob
{
    private const TZ = 'Asia/Baku';

    /**
     * The order as it would be stored, without saving anything.
     *
     * @return array{data: array, farm: ?Farm, hectares: float, start: CarbonImmutable, end: CarbonImmutable, price_per_ha: ?float}
     *
     * @throws ValidationException
     */
    public function validate(User $user, array $input): array
    {
        $cfg = config('marketplace.tractor');
        $today = CarbonImmutable::now(self::TZ)->startOfDay();

        $data = Validator::make($input, [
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
        ])->validate();

        $start = CarbonImmutable::parse($data['window_start'], self::TZ);
        $end = CarbonImmutable::parse($data['window_end'], self::TZ);
        if ($start->diffInDays($end) + 1 > $cfg['max_window_days']) {
            throw ValidationException::withMessages(['window_end' => [__('messages.tractor_window_too_long', ['days' => $cfg['max_window_days']])]]);
        }

        $farm = null;
        if (! empty($data['farm_id'])) {
            $farm = Farm::where('user_id', $user->id)->find($data['farm_id']);
            if (! $farm) {
                throw ValidationException::withMessages(['farm_id' => [__('validation.exists', ['attribute' => 'farm'])]]);
            }
        }
        $hectares = $data['hectares'] ?? ($farm?->size_hectares !== null ? (float) $farm->size_hectares : null);
        if ($hectares === null || $hectares < $cfg['min_hectares']) {
            throw ValidationException::withMessages(['hectares' => [__('validation.required', ['attribute' => 'hectares'])]]);
        }

        $price = TractorService::where('category_id', $data['category_id'])->value('reference_price_per_ha');

        return [
            'data' => $data,
            'farm' => $farm,
            'hectares' => (float) $hectares,
            'start' => $start,
            'end' => $end,
            'price_per_ha' => $price !== null ? (float) $price : null,
        ];
    }

    /** Place the order and tell the owners who could do it. */
    public function handle(User $user, array $input): Booking
    {
        abort_unless(config('marketplace.tractor.enabled'), 403, __('messages.tractor_disabled'));
        ['data' => $data, 'farm' => $farm, 'hectares' => $hectares, 'start' => $start, 'end' => $end, 'price_per_ha' => $price] = $this->validate($user, $input);

        $job = Booking::create([
            'kind' => BookingKind::TractorJob->value,
            'status' => BookingStatus::Pending->value,
            'customer_id' => $user->id,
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
            'offered_price_per_ha' => $price,
            // Open through its window; tractor-jobs:sweep closes it after.
            'scheduled_for' => $start->setTime(0, 0)->utc(),
            'notes' => $data['notes'] ?? null,
            'currency' => 'AZN',
        ]);

        $owners = TractorMatching::ownersFor($job->load('category'));
        if ($owners->isNotEmpty()) {
            Notification::send($owners, new TractorJobNotification('tractor_job_nearby', $job));
        }

        return $job;
    }
}
