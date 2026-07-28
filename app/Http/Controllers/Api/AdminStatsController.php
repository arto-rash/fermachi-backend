<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingStatus;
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
    /** How many buckets each granularity charts. */
    private const WINDOWS = [
        'hour' => 24,
        'day' => 30,
        'week' => 12,
        'month' => 12,
        'year' => 5,
    ];

    /** A visitor seen in the last N minutes counts as "live". */
    private const LIVE_MINUTES = 5;

    /**
     * Visits over time: one bucket per hour/day/week/month/year (local time),
     * plus the live-visitor count and rolling totals.
     */
    public function traffic(Request $request): JsonResponse
    {
        $data = $request->validate([
            'granularity' => ['sometimes', Rule::in(array_keys(self::WINDOWS))],
        ]);
        $granularity = $data['granularity'] ?? 'day';
        $tz = config('marketplace.stats_timezone');

        $count = self::WINDOWS[$granularity];
        $startLocal = CarbonImmutable::now($tz)->startOf($granularity)->sub($granularity, $count - 1);
        $startUtc = $startLocal->utc();

        // One pass over the window; visits = session starts, visitors = unique
        // devices (visit or heartbeat), listing_views for the second series.
        $rows = DB::select(
            "SELECT date_trunc(?, created_at AT TIME ZONE 'UTC' AT TIME ZONE ?) AS bucket,
                    COUNT(*) FILTER (WHERE type = ?) AS visits,
                    COUNT(DISTINCT visitor_id) FILTER (WHERE type IN (?, ?)) AS visitors,
                    COUNT(*) FILTER (WHERE type = ?) AS listing_views
             FROM metric_events
             WHERE created_at >= ?
             GROUP BY 1
             ORDER BY 1",
            [
                $granularity,
                $tz,
                MetricEvent::TYPE_VISIT,
                MetricEvent::TYPE_VISIT,
                MetricEvent::TYPE_HEARTBEAT,
                MetricEvent::TYPE_LISTING_VIEW,
                $startUtc,
            ],
        );
        $byBucket = collect($rows)->keyBy(fn ($r) => substr($r->bucket, 0, 19));

        // Emit every bucket in the window, zero-filled, so charts don't skip
        // quiet hours/days.
        $series = [];
        $period = $startLocal->toPeriod(CarbonImmutable::now($tz), CarbonInterval::make("1 {$granularity}"));
        foreach ($period as $cursor) {
            $key = $cursor->format('Y-m-d H:i:s');
            $row = $byBucket->get($key);
            $series[] = [
                'bucket' => $cursor->format('Y-m-d\TH:i:s'),
                'visits' => (int) ($row->visits ?? 0),
                'visitors' => (int) ($row->visitors ?? 0),
                'listing_views' => (int) ($row->listing_views ?? 0),
            ];
        }

        $presence = [MetricEvent::TYPE_VISIT, MetricEvent::TYPE_HEARTBEAT];
        $live = MetricEvent::query()
            ->whereIn('type', $presence)
            ->where('created_at', '>=', now()->subMinutes(self::LIVE_MINUTES))
            ->distinct('visitor_id')
            ->count('visitor_id');

        $visitsSince = fn (CarbonImmutable $since) => MetricEvent::query()
            ->where('type', MetricEvent::TYPE_VISIT)
            ->where('created_at', '>=', $since->utc())
            ->count();
        $nowLocal = CarbonImmutable::now($tz);

        return response()->json([
            'granularity' => $granularity,
            'timezone' => $tz,
            'live' => $live,
            'series' => $series,
            'totals' => [
                'today' => $visitsSince($nowLocal->startOfDay()),
                'last_7d' => $visitsSince($nowLocal->subDays(7)),
                'last_30d' => $visitsSince($nowLocal->subDays(30)),
            ],
            // Where the last 30 days of visits came from.
            'by_platform' => MetricEvent::query()
                ->where('type', MetricEvent::TYPE_VISIT)
                ->where('created_at', '>=', $nowLocal->subDays(30)->utc())
                ->selectRaw('COALESCE(platform, \'unknown\') AS platform, COUNT(*) AS count')
                ->groupBy('platform')
                ->pluck('count', 'platform'),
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
            ->selectRaw('listing_id, COUNT(*) AS views_count')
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
            ->leftJoinSub($views, 'v', 'v.listing_id', '=', 'listings.id')
            ->leftJoinSub($orders, 'o', 'o.listing_id', '=', 'listings.id')
            ->with('provider:id,name')
            ->select('listings.*')
            ->selectRaw('COALESCE(v.views_count, 0) AS views_count')
            ->selectRaw('COALESCE(o.orders_count, 0) AS orders_count')
            ->selectRaw('COALESCE(o.completed_count, 0) AS completed_count')
            ->selectRaw(
                'CASE WHEN COALESCE(v.views_count, 0) > 0
                      THEN ROUND(COALESCE(o.orders_count, 0)::numeric / v.views_count, 4)
                      ELSE NULL END AS conversion',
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
