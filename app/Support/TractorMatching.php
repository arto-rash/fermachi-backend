<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\OperatorInvite;
use App\Models\TractorService;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Who can take a tractor job (FLOWS.md "Traktor işi"): approved tractor-side
 * accounts with an active tractor that does the work (or its parent), based
 * within its own radius of the job. The price is fixed when the farmer orders,
 * so a tractor's own rate doesn't filter.
 */
class TractorMatching
{
    /** Kilometres between two points (haversine). */
    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $r * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Active tractors (with owner) that can do this job, each with its
     * `distance_km` and its `rate` for the work, nearest first. With a user:
     * the ones they may take it with, their own or a company's they drive.
     *
     * @return Collection<int, Equipment>
     */
    public static function tractorsFor(Booking $job, ?User $owner = null): Collection
    {
        if ($job->location_lat === null || $job->category_id === null) {
            return collect();
        }
        $works = Category::ancestorIds($job->category_id);

        return Equipment::query()
            ->active()
            ->approved()
            ->whereHas('category', fn ($c) => $c->where('slug', 'tractor'))
            ->whereNotNull('base_lat')
            ->where('user_id', '!=', $job->customer_id)
            ->when($owner, fn ($q) => $q->usableBy($owner))
            // The tractor side, approved on either form (User::isApprovedOwner).
            ->whereHas('user', fn ($u) => $u->where('is_active', true)
                ->where(fn ($q) => $q->where('is_tractor_owner', true)->orWhere('is_operator', true))
                ->where(fn ($q) => $q->where('owner_status', 'approved')->orWhere('operator_status', 'approved')))
            ->whereHas('functions', fn ($f) => $f->whereIn('categories.id', $works))
            ->with(['user', 'functions' => fn ($f) => $f->whereIn('categories.id', $works)])
            ->get()
            ->map(function (Equipment $e) use ($job) {
                $e->setAttribute('distance_km', round(self::distanceKm((float) $e->base_lat, (float) $e->base_lng, (float) $job->location_lat, (float) $job->location_lng), 1));
                // The work's own rate wins over a parent's (şum over plowing).
                $fn = $e->functions->sortByDesc(fn ($f) => $f->id === $job->category_id)->first();
                $e->setAttribute('rate', $fn?->pivot?->price_per_ha !== null ? (float) $fn->pivot->price_per_ha : null);
                $e->setAttribute('ha_per_day', $fn?->pivot?->ha_per_day !== null ? (float) $fn->pivot->ha_per_day : null);

                return $e;
            })
            ->filter(fn (Equipment $e) => $e->distance_km <= $e->service_radius_km)
            ->sortBy('distance_km')
            ->values();
    }

    /**
     * The works of these jobs that sit inside one of the owner's tractors'
     * radius (the jobs nothing of theirs matched), so the owner can add the
     * work to a tractor. Each work once, most asked first.
     *
     * @param  Collection<int, Booking>  $jobs
     * @return list<array{id: int, name: string, slug: string, jobs: int}>
     */
    public static function missedWorks(Collection $jobs, User $owner): array
    {
        $tractors = self::baseTractors($owner);
        if ($tractors->isEmpty()) {
            return [];
        }

        return $jobs
            ->filter(fn (Booking $job) => $job->location_lat !== null && $job->category !== null && $tractors->contains(
                fn (Equipment $e) => self::distanceKm((float) $e->base_lat, (float) $e->base_lng, (float) $job->location_lat, (float) $job->location_lng) <= $e->service_radius_km
            ))
            ->groupBy('category_id')
            ->map(fn (Collection $g) => ['id' => (int) $g->first()->category_id, 'name' => (string) $g->first()->category->name, 'slug' => (string) $g->first()->category->slug, 'jobs' => $g->count()])
            ->sortByDesc('jobs')
            ->values()
            ->all();
    }

    /**
     * Every open job is shown to the tractor side, near or far. One a tractor
     * of theirs fits gets `can_take` (and the fitting tractors, via
     * decorateForOwner); any other gets the reason, so the screen can say why
     * and point to WhatsApp. `distance_km` is from their nearest tractor base,
     * else their home; `reach_km` is their widest tractor radius.
     *
     * @param  Collection<int, Equipment>  $tractors  the user's active, approved tractors with a base
     * @param  bool|null  $hasUnapproved  whether they have a tractor still waiting for an admin (null: look it up)
     */
    public static function describeForTaker(Booking $job, User $user, Collection $tractors, ?bool $hasUnapproved = null): void
    {
        $job->setAttribute('reach_km', $tractors->isNotEmpty() ? (int) $tractors->max('service_radius_km') : null);
        if ($user->isApprovedOwner() && self::decorateForOwner($job, $user)) {
            $job->setAttribute('can_take', true);
            $job->setAttribute('cannot_take_reason', null);

            return;
        }
        $lat = (float) $job->location_lat;
        $lng = (float) $job->location_lng;
        $inReach = $tractors->filter(fn (Equipment $e) => self::distanceKm((float) $e->base_lat, (float) $e->base_lng, $lat, $lng) <= $e->service_radius_km);
        $distance = $job->location_lat === null ? null : match (true) {
            $tractors->isNotEmpty() => $tractors->min(fn (Equipment $e) => self::distanceKm((float) $e->base_lat, (float) $e->base_lng, $lat, $lng)),
            $user->home_lat !== null => self::distanceKm((float) $user->home_lat, (float) $user->home_lng, $lat, $lng),
            default => null,
        };
        $job->setAttribute('distance_km', $distance !== null ? round($distance, 1) : null);
        $job->setAttribute('can_take', false);
        $job->setAttribute('cannot_take_reason', match (true) {
            ! $user->isApprovedOwner() => 'not_approved',
            // None approved: none at all, or the admin hasn't approved one yet.
            $tractors->isEmpty() => ($hasUnapproved ?? self::hasUnapprovedTractor($user)) ? 'tractor_pending' : 'no_tractor',
            $inReach->isEmpty() => 'too_far',
            default => 'work_not_done',
        });
    }

    /**
     * The active, approved tractors with a base the user may take jobs with
     * (owned or assigned), for describeForTaker and missedWorks.
     *
     * @return Collection<int, Equipment>
     */
    public static function baseTractors(User $user): Collection
    {
        return Equipment::query()
            ->active()
            ->approved()
            ->usableBy($user)
            ->whereHas('category', fn ($c) => $c->where('slug', 'tractor'))
            ->whereNotNull('base_lat')
            ->get(['id', 'base_lat', 'base_lng', 'service_radius_km']);
    }

    /**
     * An active tractor of theirs (or one a company assigned them) is waiting
     * for, or was refused by, an admin.
     */
    public static function hasUnapprovedTractor(User $user): bool
    {
        return Equipment::query()->active()->unapprovedTractor()->usableBy($user)->exists();
    }

    /**
     * People to tell about a new job: each fitting tractor's owner and the
     * approved operators assigned to it, nearest tractor first, each person
     * once, capped.
     *
     * @return Collection<int, User>
     */
    public static function ownersFor(Booking $job): Collection
    {
        return self::tractorsFor($job)
            ->load(['operators' => fn ($o) => $o->where('is_active', true)])
            ->flatMap(fn (Equipment $e) => [$e->user, ...$e->operators->filter(fn (User $u) => $u->isApprovedOwner())])
            ->reject(fn (User $u) => $u->id === $job->customer_id)
            ->unique('id')
            ->take((int) config('marketplace.tractor.notify_max_recipients'))
            ->values();
    }

    /** Whole days this tractor needs for the area (at least one). */
    public static function daysNeeded(float $hectares, ?float $haPerDay): int
    {
        if ($haPerDay === null || $haPerDay <= 0 || $hectares <= 0) {
            return 1;
        }

        return max(1, (int) ceil($hectares / $haPerDay));
    }

    /**
     * The first run of free days in the window for the work: as many days as
     * it needs, else as many as fit before the next busy day. Null dates when
     * nothing in the window is free.
     *
     * @param  list<array{start:string,end:string}>  $busy
     * @return array{0:?string,1:?string}
     */
    public static function firstFreeRun(CarbonInterface $from, CarbonInterface $to, array $busy, int $days): array
    {
        $isBusy = function (string $d) use ($busy): bool {
            foreach ($busy as $r) {
                if ($d >= $r['start'] && $d <= $r['end']) {
                    return true;
                }
            }

            return false;
        };
        $last = $to->toDateString();
        $best = null;
        for ($d = $from->copy()->startOfDay(); $d->toDateString() <= $last; $d = $d->addDay()) {
            $day = $d->toDateString();
            if ($isBusy($day)) {
                continue;
            }
            // Walk forward from this free day while days stay free.
            $end = $day;
            $n = 1;
            $next = $d->copy();
            while ($n < $days) {
                $next = $next->addDay();
                $nd = $next->toDateString();
                if ($nd > $last || $isBusy($nd)) {
                    break;
                }
                $end = $nd;
                $n++;
            }
            if ($n >= $days) {
                return [$day, $end];
            }
            $best ??= [$day, $end];
        }

        return $best ?? [null, null];
    }

    /**
     * What an owner sees on an open job: distance and the tractors of theirs
     * that fit (free on the window, the days taking it would book). False when
     * none of their tractors fits.
     */
    public static function decorateForOwner(Booking $job, User $owner): bool
    {
        $tractors = self::tractorsFor($job, $owner);
        if ($tractors->isEmpty()) {
            return false;
        }
        $job->setAttribute('distance_km', $tractors->first()->distance_km);
        // Free = at least one day of the window left; the offer picks exact days
        // (checked again on send), and the busy days are shown to pick around.
        $today = now('Asia/Baku')->startOfDay();
        $from = $job->window_start->lt($today) ? $today : $job->window_start;
        $job->setAttribute('matching_equipment', $tractors->map(function (Equipment $e) use ($job, $from) {
            $days = TractorAvailability::tractorDays($e->id, $from, $job->window_end);
            $needed = self::daysNeeded((float) $job->estimated_hectares, $e->ha_per_day);
            [$start, $end] = self::firstFreeRun($from, $job->window_end, $days['busy'], $needed);

            return [
                'id' => $e->id,
                'name' => $e->name,
                'rate' => $e->rate,
                'distance_km' => $e->distance_km,
                'free' => $days['free'],
                'busy' => $days['busy'],
                // What the offer form starts with, so most owners just press send.
                'days_needed' => $needed,
                'suggested_start' => $start,
                'suggested_end' => $end,
            ];
        })->values()->all());

        return true;
    }

    /**
     * Operators an owner can invite to a won job: approved and available,
     * drive this tractor's type, the job inside their own radius, free on the
     * job's days, not the farmer or owner, and haven't turned this job down.
     * Best rated first, then nearest.
     *
     * @return Collection<int, User>
     */
    public static function operatorsFor(Booking $job): Collection
    {
        if ($job->location_lat === null || $job->start_date === null) {
            return collect();
        }
        $type = $job->equipment?->category_id;
        $declined = $job->operatorInvites()->where('status', OperatorInvite::DECLINED)->pluck('operator_id');

        return User::query()
            ->where('is_operator', true)
            ->where('operator_status', 'approved')
            ->where('is_active', true)
            ->whereNotIn('id', array_filter([$job->customer_id, $job->provider_id]))
            ->whereNotIn('id', $declined)
            ->whereHas('operatorProfile', fn ($p) => $p->where('is_available', true)
                ->when($type, fn ($q) => $q->whereHas('machineTypes', fn ($m) => $m->whereKey($type))))
            ->with(['operatorProfile.machineTypes'])
            ->get()
            // The profile's home, else the account's.
            ->filter(fn (User $u) => ($u->operatorProfile->home_lat ?? $u->home_lat) !== null)
            ->map(function (User $u) use ($job) {
                $p = $u->operatorProfile;
                $lat = (float) ($p->home_lat ?? $u->home_lat);
                $lng = (float) ($p->home_lng ?? $u->home_lng);
                $u->setAttribute('distance_km', round(self::distanceKm($lat, $lng, (float) $job->location_lat, (float) $job->location_lng), 1));

                return $u;
            })
            ->filter(fn (User $u) => $u->distance_km <= $u->operatorProfile->radius_km)
            ->filter(fn (User $u) => TractorAvailability::operatorFree($u->id, $job->start_date, $job->end_date, $job->id))
            ->sortBy(fn (User $u) => [-(float) $u->rating_avg, $u->distance_km])
            ->values();
    }

    /**
     * Categories ordered through the tractor-job flow, not as an open request
     * (FLOWS.md "Traktor işi" → Cutover): every tractor work, and a parent
     * whose children are all tractor works, except `legacy_request_slugs`.
     *
     * @return array<int, true>
     */
    public static function tractorFlowCategoryIds(): array
    {
        // Once per app instance (a request, a test).
        if (app()->bound('tractor.flow_category_ids')) {
            return app('tractor.flow_category_ids');
        }
        $works = TractorService::query()->active()->pluck('category_id')->flip()->map(fn () => true)->all();
        $keep = (array) config('marketplace.tractor.legacy_request_slugs', []);
        $ids = $works;
        Category::query()->whereIn('id', Category::query()->whereIn('id', array_keys($works))->pluck('parent_id')->filter())
            ->whereNotIn('slug', $keep)
            ->with('children:id,parent_id')
            ->get()
            ->each(function (Category $parent) use (&$ids, $works) {
                if ($parent->children->isNotEmpty() && $parent->children->every(fn ($c) => isset($works[$c->id]))) {
                    $ids[$parent->id] = true;
                }
            });
        foreach (Category::query()->whereIn('slug', $keep)->pluck('id') as $id) {
            unset($ids[$id]);
        }

        app()->instance('tractor.flow_category_ids', $ids);

        return $ids;
    }
}
