<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingStatus;
use App\Enums\ListingSource;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Listing;
use App\Models\MetricEvent;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Traffic + per-listing analytics for the admin dashboard, aggregated at read
 * time from metric_events (visits/heartbeats/listing views) and bookings.
 */
class AdminStatsController extends Controller
{
    private const GRANULARITIES = ['hour', 'day', 'week', 'month', 'year'];

    /** A visitor seen in the last N minutes counts as "live". */
    private const LIVE_MINUTES = 5;

    /**
     * Visits over time for one navigable period (local time): the anchor date's
     * day (hourly), month (daily), trailing 12 weeks (weekly), year (monthly)
     * or 5 years (yearly). Ships everything the dashboard shows for that slice:
     * the zero-filled series, period + previous-period totals (deltas), the
     * per-platform visit split, and the live count split by platform.
     */
    public function traffic(Request $request): JsonResponse
    {
        $data = $request->validate([
            'granularity' => ['sometimes', Rule::in(self::GRANULARITIES)],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            // Custom range (the date picker); inclusive of both days. `nullable`
            // rather than `sometimes` so required_with still binds the pair.
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
        ]);
        $tz = config('marketplace.stats_timezone');
        $now = CarbonImmutable::now($tz);
        $custom = isset($data['from'], $data['to']);

        if ($custom) {
            $start = CarbonImmutable::createFromFormat('Y-m-d', $data['from'], $tz)->startOfDay();
            $end = CarbonImmutable::createFromFormat('Y-m-d', $data['to'], $tz)->startOfDay()->addDay();
            $prevStart = $start->sub($start->diffAsCarbonInterval($end));
            // Bucket the span at a readable resolution unless one was asked for.
            $spanDays = max(1, $start->diffInDays($end));
            $granularity = $data['granularity'] ?? match (true) {
                $spanDays <= 2 => 'hour',
                $spanDays <= 92 => 'day',
                $spanDays <= 730 => 'month',
                default => 'year',
            };
        } else {
            $granularity = $data['granularity'] ?? 'day';
            $anchor = isset($data['date'])
                ? CarbonImmutable::createFromFormat('Y-m-d', $data['date'], $tz)->startOfDay()
                : $now;
            if ($anchor->greaterThan($now)) {
                $anchor = $now;
            }

            // The window the anchor falls in, its exclusive end, and where the
            // equally-sized previous window starts (for the delta chips).
            [$start, $end, $prevStart] = match ($granularity) {
                'hour' => [$s = $anchor->startOfDay(), $s->addDay(), $s->subDay()],
                'day' => [$s = $anchor->startOfMonth(), $s->addMonth(), $s->subMonth()],
                'week' => [$s = $anchor->startOfWeek()->subWeeks(11), $s->addWeeks(12), $s->subWeeks(12)],
                'month' => [$s = $anchor->startOfYear(), $s->addYear(), $s->subYear()],
                'year' => [$s = $anchor->startOfYear()->subYears(4), $s->addYears(5), $s->subYears(5)],
            };
        }

        // One pass over the window; visits = session starts, visitors = unique
        // devices (visit or heartbeat), listing_views for the second series.
        $rows = DB::select(
            "SELECT date_trunc(?, created_at AT TIME ZONE 'UTC' AT TIME ZONE ?) AS bucket,
                    COUNT(*) FILTER (WHERE type = ?) AS visits,
                    COUNT(DISTINCT visitor_id) FILTER (WHERE type IN (?, ?)) AS visitors,
                    COUNT(*) FILTER (WHERE type = ?) AS listing_views
             FROM metric_events
             WHERE created_at >= ? AND created_at < ? AND ".MetricEvent::REAL_SQL."
             GROUP BY 1
             ORDER BY 1",
            [
                $granularity,
                $tz,
                MetricEvent::TYPE_VISIT,
                MetricEvent::TYPE_VISIT,
                MetricEvent::TYPE_HEARTBEAT,
                MetricEvent::TYPE_LISTING_VIEW,
                $start->utc(),
                $end->utc(),
            ],
        );
        $byBucket = collect($rows)->keyBy(fn ($r) => substr($r->bucket, 0, 19));

        // Emit every bucket in the window, zero-filled, so charts don't skip
        // quiet hours/days — but stop at "now": future buckets aren't zeros,
        // they don't exist yet.
        $series = [];
        $seriesEnd = $end->subSecond()->min($now);
        $period = $start->toPeriod($seriesEnd, CarbonInterval::make("1 {$granularity}"));
        foreach ($period as $cursor) {
            $row = $byBucket->get($cursor->format('Y-m-d H:i:s'));
            $series[] = [
                'bucket' => $cursor->format('Y-m-d\TH:i:s'),
                'visits' => (int) ($row->visits ?? 0),
                'visitors' => (int) ($row->visitors ?? 0),
                'listing_views' => (int) ($row->listing_views ?? 0),
            ];
        }

        // Period totals + the equally-sized previous period, for delta chips.
        $totalsBetween = function (CarbonImmutable $from, CarbonImmutable $to): array {
            $r = DB::selectOne(
                'SELECT COUNT(*) FILTER (WHERE type = ?) AS visits,
                        COUNT(DISTINCT visitor_id) FILTER (WHERE type IN (?, ?)) AS visitors,
                        COUNT(*) FILTER (WHERE type = ?) AS listing_views
                 FROM metric_events
                 WHERE created_at >= ? AND created_at < ? AND '.MetricEvent::REAL_SQL,
                [
                    MetricEvent::TYPE_VISIT,
                    MetricEvent::TYPE_VISIT,
                    MetricEvent::TYPE_HEARTBEAT,
                    MetricEvent::TYPE_LISTING_VIEW,
                    $from->utc(),
                    $to->utc(),
                ],
            );

            return [
                'visits' => (int) $r->visits,
                'visitors' => (int) $r->visitors,
                'listing_views' => (int) $r->listing_views,
            ];
        };

        // Who is on right now, split by client (unique devices per platform).
        $presence = [MetricEvent::TYPE_VISIT, MetricEvent::TYPE_HEARTBEAT];
        $liveSince = now()->subMinutes(self::LIVE_MINUTES);
        $liveByPlatform = MetricEvent::query()->real()
            ->whereIn('type', $presence)
            ->where('created_at', '>=', $liveSince)
            ->selectRaw("COALESCE(platform, 'unknown') AS platform, COUNT(DISTINCT visitor_id) AS count")
            ->groupBy('platform')
            ->pluck('count', 'platform');
        $liveTotal = MetricEvent::query()->real()
            ->whereIn('type', $presence)
            ->where('created_at', '>=', $liveSince)
            ->distinct('visitor_id')
            ->count('visitor_id');

        return response()->json([
            'granularity' => $granularity,
            'timezone' => $tz,
            'period' => [
                'custom' => $custom,
                'start' => $start->format('Y-m-d'),
                // Inclusive last day, for the header label.
                'end' => $end->subDay()->format('Y-m-d'),
                // Anchor dates the prev/next arrows navigate to (preset mode).
                'prev_date' => $start->subDay()->format('Y-m-d'),
                'next_date' => $end->format('Y-m-d'),
                'has_next' => ! $custom && $end->lessThanOrEqualTo($now),
            ],
            'live' => ['total' => $liveTotal, 'by_platform' => $liveByPlatform],
            'series' => $series,
            'totals' => $totalsBetween($start, $end),
            'prev' => $totalsBetween($prevStart, $start),
            // Where this period's visits came from (the pie).
            'by_platform' => MetricEvent::query()->real()
                ->where('type', MetricEvent::TYPE_VISIT)
                ->whereBetween('created_at', [$start->utc(), $end->utc()])
                ->selectRaw("COALESCE(platform, 'unknown') AS platform, COUNT(*) AS count")
                ->groupBy('platform')
                ->pluck('count', 'platform'),
        ]);
    }

    /**
     * The visit log behind the traffic numbers: one row per session start,
     * with when it happened, which client it came from, the device, and what
     * the visitor did afterwards (how long they stayed, how many listings they
     * opened). This is what makes "are these real people?" answerable without
     * shell access.
     */
    public function visitors(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'required_with:to'],
            'to' => ['nullable', 'date_format:Y-m-d', 'required_with:from', 'after_or_equal:from'],
            'platform' => ['sometimes', Rule::in(MetricEvent::PLATFORMS)],
        ]);
        $tz = config('marketplace.stats_timezone');

        $query = MetricEvent::query()->real()->where('metric_events.type', MetricEvent::TYPE_VISIT);
        if (isset($data['from'], $data['to'])) {
            $query->whereBetween('metric_events.created_at', [
                CarbonImmutable::createFromFormat('Y-m-d', $data['from'], $tz)->startOfDay()->utc(),
                CarbonImmutable::createFromFormat('Y-m-d', $data['to'], $tz)->endOfDay()->utc(),
            ]);
        }
        if (isset($data['platform'])) {
            $query->where('metric_events.platform', $data['platform']);
        }

        // What the same visitor did in the 30 minutes after landing: their last
        // sign of life (dwell) and how many listings they opened.
        $page = $query
            ->leftJoin(DB::raw('LATERAL (
                SELECT MAX(x.created_at) AS last_seen,
                       COUNT(*) FILTER (WHERE x.type = \'listing_view\') AS views
                FROM metric_events x
                WHERE x.visitor_id = metric_events.visitor_id
                  AND x.created_at >= metric_events.created_at
                  AND x.created_at < metric_events.created_at + interval \'30 minutes\'
            ) act'), fn ($join) => $join->on(DB::raw('true'), DB::raw('true')))
            ->with('user:id,name')
            ->select('metric_events.*', 'act.last_seen', 'act.views')
            ->orderByDesc('metric_events.created_at')
            ->paginate(min(200, max(1, $request->integer('per_page', 20))));

        $rows = $page->getCollection()->map(function (MetricEvent $e) {
            $client = MetricEvent::describeClient($e->user_agent, $e->platform);
            $stayed = $e->last_seen ? max(0, strtotime((string) $e->last_seen) - strtotime((string) $e->created_at)) : 0;

            return [
                'id' => $e->id,
                'at' => $e->created_at?->toIso8601String(),
                'platform' => $e->platform,
                'device' => $client['device'],
                'os' => $client['os'],
                'in_app' => $client['in_app'],
                /** Seconds between landing and the visitor's last signal. */
                'stayed_seconds' => $stayed,
                'listing_views' => (int) ($e->views ?? 0),
                'user' => $e->user ? ['id' => $e->user->id, 'name' => $e->user->name] : null,
            ];
        });

        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
        ]);
    }

    /**
     * Per-listing funnel: detail views, orders placed, orders completed, and
     * conversion (orders / views). Sortable; optional rolling window (?days=).
     */
    public function listings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sort' => ['sometimes', Rule::in(['views', 'orders', 'conversion'])],
            'days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'q' => ['sometimes', 'string', 'max:100'],
        ]);
        $sort = $data['sort'] ?? 'views';
        $since = isset($data['days']) ? now()->subDays((int) $data['days']) : null;

        $views = MetricEvent::query()
            // Distinct visitors alongside raw opens: a refresh counts as another
            // open, so the two together say whether ten views are ten people or
            // one person reloading.
            ->selectRaw('listing_id, COUNT(*) AS views_count, COUNT(DISTINCT visitor_id) AS viewers_count')
            ->where('type', MetricEvent::TYPE_LISTING_VIEW)
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->groupBy('listing_id');

        $orders = Booking::query()
            ->selectRaw(
                'listing_id, COUNT(*) AS orders_count, COUNT(*) FILTER (WHERE status = ?) AS completed_count',
                [BookingStatus::Completed->value],
            )
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->groupBy('listing_id');

        $page = Listing::query()
            // Imported rows are included: they cannot be ordered, so they have
            // no conversion, but what people open is exactly what this report
            // is for and excluding them emptied it once the catalogue became
            // mostly imported.
            ->leftJoinSub($views, 'v', 'v.listing_id', '=', 'listings.id')
            ->leftJoinSub($orders, 'o', 'o.listing_id', '=', 'listings.id')
            ->with('provider:id,name')
            ->select('listings.*')
            ->selectRaw('COALESCE(v.views_count, 0) AS views_count')
            ->selectRaw('COALESCE(v.viewers_count, 0) AS viewers_count')
            ->selectRaw('COALESCE(o.orders_count, 0) AS orders_count')
            ->selectRaw('COALESCE(o.completed_count, 0) AS completed_count')
            // Null, not zero, when there is nothing to convert: an imported
            // listing cannot be ordered at all, and "0%" would read as demand
            // that failed rather than a path that does not exist.
            ->selectRaw(
                "CASE WHEN source <> ? THEN NULL
                      WHEN COALESCE(v.views_count, 0) > 0
                      THEN ROUND(COALESCE(o.orders_count, 0)::numeric / v.views_count, 4)
                      ELSE NULL END AS conversion",
                [ListingSource::Fermachi->value],
            )
            ->when(isset($data['q']), fn ($q) => $q->where('listings.title', 'ilike', '%'.$data['q'].'%'))
            ->orderByRaw(match ($sort) {
                'orders' => 'orders_count DESC',
                'conversion' => 'conversion DESC NULLS LAST',
                default => 'views_count DESC',
            })
            ->orderBy('listings.id')
            ->paginate(min(1000, max(1, $request->integer('per_page', 25))));

        $rows = $page->getCollection()->map(fn (Listing $l) => [
            'id' => $l->id,
            'title' => $l->title,
            'type' => $l->type,
            'status' => $l->status,
            'approval_status' => $l->approval_status,
            'price' => $l->price,
            'price_unit' => $l->price_unit,
            'currency' => $l->currency,
            'photo_url' => $l->photo_url,
            'provider' => $l->provider ? ['id' => $l->provider->id, 'name' => $l->provider->name] : null,
            'views' => (int) $l->views_count,
            'viewers' => (int) $l->viewers_count,
            'source' => $l->source,
            'orders' => (int) $l->orders_count,
            'completed' => (int) $l->completed_count,
            'conversion' => $l->conversion !== null ? (float) $l->conversion : null,
        ]);

        // Same {data, meta} envelope the web client's Paginated type expects.
        return response()->json([
            'data' => $rows,
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
            ],
        ]);
    }
}
