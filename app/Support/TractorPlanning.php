<?php

namespace App\Support;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\TractorService;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * An owner's year at a glance (FLOWS.md "Traktor işi" → Planning):
 *  - demand: hectares per work and month within reach of their tractors
 *    (open requests, jobs others already won, and the same months last year);
 *  - their own committed hectares and how full each tractor is per month
 *    (booked ha against ha/day × working days);
 *  - the economics per hectare at the reference costs: price − fuel −
 *    operator − commission = net. Clients recompute with their own fuel
 *    price and a "win X% of nearby demand" share.
 */
class TractorPlanning
{
    /** Statuses that hold a slot (won and not finished or cancelled). */
    private const COMMITTED = [BookingStatus::Accepted, BookingStatus::Scheduled, BookingStatus::InProgress];

    /** @var array<int, int|null> category id → parent id */
    private array $parents;

    public function __construct(private readonly User $owner, private readonly int $year)
    {
        $this->parents = Category::query()->pluck('parent_id', 'id')->all();
    }

    /** @return array<string, mixed> */
    public function build(): array
    {
        $tractors = Equipment::query()->active()->approved()
            ->where('user_id', $this->owner->id)
            ->whereHas('category', fn ($c) => $c->where('slug', 'tractor'))
            ->with('functions')
            ->get();
        $services = TractorService::query()->active()->with('category')->orderBy('sort_order')->get();
        $fuelPrice = TractorService::fuelPrice();
        $commission = (float) config('marketplace.tractor.commission_rate');

        // The works at least one of my tractors does (directly or via a parent).
        $myWorks = $services->filter(fn (TractorService $s) => $tractors->contains(fn (Equipment $e) => $this->does($e, $s->category_id)))->values();

        $jobs = $this->jobsNearby($tractors);
        $months = fn () => array_fill(1, 12, 0.0);
        $demand = [];
        foreach ($myWorks as $s) {
            $demand[$s->category_id] = ['open' => $months(), 'won_by_others' => $months(), 'mine' => $months(), 'last_year' => $months()];
        }
        foreach ($jobs as $job) {
            $sid = $this->serviceFor($job->category_id, $myWorks);
            if ($sid === null) {
                continue;
            }
            $ha = (float) $job->estimated_hectares;
            $worked = (float) ($job->actual_hectares ?? $ha);
            if ($job->status === BookingStatus::Completed && $job->start_date->year < $this->year) {
                $demand[$sid]['last_year'][(int) $job->start_date->month] += $worked;
            } elseif ($job->status === BookingStatus::Completed) {
                // Done this year: mine, or someone else's.
                $key = $job->provider_id === $this->owner->id ? 'mine' : 'won_by_others';
                $demand[$sid][$key][(int) $job->start_date->month] += $worked;
            } elseif ($job->status === BookingStatus::Pending) {
                $demand[$sid]['open'][(int) $job->window_start->month] += $ha;
            } elseif ($job->provider_id === $this->owner->id) {
                $demand[$sid]['mine'][(int) $job->start_date->month] += $ha;
            } else {
                $demand[$sid]['won_by_others'][(int) $job->start_date->month] += $ha;
            }
        }

        return [
            'year' => $this->year,
            'fuel_price_per_l' => $fuelPrice,
            'commission_rate' => $commission,
            'working_days_per_month' => (int) config('marketplace.tractor.working_days_per_month'),
            'services' => $myWorks->map(fn (TractorService $s) => $this->economics($s, $tractors, $fuelPrice, $commission) + [
                'demand' => array_map(fn ($m) => array_values(array_map(fn ($v) => round($v, 2), $m)), $demand[$s->category_id]),
            ])->values(),
            'tractors' => $tractors->map(fn (Equipment $e) => $this->capacity($e))->values(),
        ];
    }

    /**
     * Per hectare at the reference costs. The price is this owner's own rate
     * for the work (their first tractor that has one), else the reference.
     *
     * @return array<string, mixed>
     */
    public function economics(TractorService $s, Collection $tractors, float $fuelPrice, float $commission): array
    {
        $rate = $tractors->map(fn (Equipment $e) => $e->functions->firstWhere('id', $s->category_id)?->pivot?->price_per_ha)->filter()->first();
        $price = $rate !== null ? (float) $rate : (float) $s->reference_price_per_ha;
        $fuel = round((float) $s->fuel_l_per_ha * $fuelPrice, 2);
        $operator = (float) ($s->operator_rate_per_ha ?? 0);
        $fee = round($price * $commission, 2);

        return [
            'category_id' => $s->category_id,
            'slug' => $s->category?->slug,
            'name' => $s->category?->name,
            'reference_price_per_ha' => (float) $s->reference_price_per_ha,
            'my_price_per_ha' => $rate !== null ? (float) $rate : null,
            'price_per_ha' => $price,
            'fuel_l_per_ha' => (float) $s->fuel_l_per_ha,
            'fuel_cost_per_ha' => $fuel,
            'operator_per_ha' => $operator,
            'commission_per_ha' => $fee,
            'net_per_ha' => round($price - $fuel - $operator - $fee, 2),
        ];
    }

    /** Booked hectares per month against what the tractor can do in a month. */
    private function capacity(Equipment $e): array
    {
        $perDay = $e->ha_per_day !== null ? (float) $e->ha_per_day
            : ($e->functions->pluck('pivot.ha_per_day')->filter()->avg() ?? (float) config('marketplace.tractor.default_ha_per_day'));
        $days = (int) config('marketplace.tractor.working_days_per_month');
        $booked = array_fill(1, 12, 0.0);
        Booking::query()->where('kind', BookingKind::TractorJob->value)
            ->where('equipment_id', $e->id)
            ->whereIn('status', array_map(fn ($s) => $s->value, [...self::COMMITTED, BookingStatus::Completed]))
            ->whereYear('start_date', $this->year)
            ->get(['start_date', 'estimated_hectares', 'actual_hectares'])
            ->each(function (Booking $b) use (&$booked) {
                $booked[(int) $b->start_date->month] += (float) ($b->actual_hectares ?? $b->estimated_hectares);
            });

        return [
            'id' => $e->id,
            'name' => $e->name,
            'make' => $e->make,
            'model' => $e->model,
            'horsepower' => $e->horsepower,
            'ha_per_day' => round((float) $perDay, 2),
            'ha_per_day_estimated' => $e->ha_per_day === null && $e->functions->pluck('pivot.ha_per_day')->filter()->isEmpty(),
            'capacity_per_month' => round((float) $perDay * $days, 2),
            'booked' => array_values(array_map(fn ($v) => round($v, 2), $booked)),
        ];
    }

    /**
     * Tractor jobs this year (and last year's completed ones) inside the
     * radius of at least one of my tractors that does the work.
     *
     * @return Collection<int, Booking>
     */
    private function jobsNearby(Collection $tractors): Collection
    {
        if ($tractors->isEmpty()) {
            return collect();
        }
        $y = $this->year;

        return Booking::query()
            ->where('kind', BookingKind::TractorJob->value)
            ->whereNotNull('location_lat')
            ->where('customer_id', '!=', $this->owner->id)
            ->where(fn ($q) => $q
                ->where(fn ($o) => $o->where('status', BookingStatus::Pending->value)->whereYear('window_start', $y))
                ->orWhere(fn ($c) => $c->whereIn('status', array_map(fn ($s) => $s->value, self::COMMITTED))->whereYear('start_date', $y))
                ->orWhere(fn ($d) => $d->where('status', BookingStatus::Completed->value)->whereYear('start_date', '>=', $y - 1)->whereYear('start_date', '<=', $y)))
            ->get()
            ->filter(fn (Booking $job) => $tractors->contains(fn (Equipment $e) => $e->base_lat !== null
                && $this->does($e, $job->category_id)
                && TractorMatching::distanceKm((float) $e->base_lat, (float) $e->base_lng, (float) $job->location_lat, (float) $job->location_lng) <= $e->service_radius_km))
            ->values();
    }

    /** The tractor does this work, or a parent of it. */
    private function does(Equipment $e, ?int $categoryId): bool
    {
        return $categoryId !== null && $e->functions->pluck('id')->intersect($this->ancestors($categoryId))->isNotEmpty();
    }

    /** The planning row a job counts under: its work, or the nearest listed ancestor. */
    private function serviceFor(?int $categoryId, Collection $works): ?int
    {
        if ($categoryId === null) {
            return null;
        }
        foreach ($this->ancestors($categoryId) as $id) {
            if ($works->contains('category_id', $id)) {
                return $id;
            }
        }

        return null;
    }

    /** @return array<int, int> */
    private function ancestors(int $id): array
    {
        $out = [];
        while ($id !== null && ! in_array($id, $out, true)) {
            $out[] = $id;
            $id = $this->parents[$id] ?? null;
        }

        return $out;
    }
}
