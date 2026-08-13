<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Listing;
use App\Models\MetricEvent;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->assignRole(UserRole::Admin->value);

        return $u;
    }

    // ---- visit / heartbeat ping -------------------------------------------

    public function test_a_guest_can_report_a_visit(): void
    {
        $this->postJson('/api/metrics/visit', [
            'visitor_id' => 'v-guest-1',
            'platform' => 'web',
            'new_session' => true,
        ])->assertNoContent();

        $this->assertDatabaseHas('metric_events', [
            'type' => MetricEvent::TYPE_VISIT,
            'visitor_id' => 'v-guest-1',
            'platform' => 'web',
            'user_id' => null,
        ]);
    }

    public function test_a_repeat_ping_is_a_heartbeat_and_keeps_the_user(): void
    {
        Sanctum::actingAs($member = User::factory()->create());

        $this->postJson('/api/metrics/visit', [
            'visitor_id' => 'v-member',
            'platform' => 'mobile',
        ])->assertNoContent();

        $this->assertDatabaseHas('metric_events', [
            'type' => MetricEvent::TYPE_HEARTBEAT,
            'visitor_id' => 'v-member',
            'user_id' => $member->id,
        ]);
    }

    public function test_an_unknown_platform_is_rejected(): void
    {
        $this->postJson('/api/metrics/visit', [
            'visitor_id' => 'v-x',
            'platform' => 'desktop',
        ])->assertUnprocessable();
    }

    public function test_bot_visits_are_accepted_but_not_recorded(): void
    {
        $this->postJson('/api/metrics/visit', [
            'visitor_id' => 'v-bot',
            'platform' => 'web',
            'new_session' => true,
        ], ['User-Agent' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'])
            ->assertNoContent();

        $this->assertDatabaseCount('metric_events', 0);
    }

    public function test_the_native_mobile_ua_is_exempt_from_the_bot_filter(): void
    {
        // Android's networking stack identifies as okhttp; that's a person.
        $this->postJson('/api/metrics/visit', [
            'visitor_id' => 'v-android',
            'platform' => 'mobile',
            'new_session' => true,
        ], ['User-Agent' => 'okhttp/4.12.0'])->assertNoContent();

        $this->assertDatabaseCount('metric_events', 1);
    }

    // ---- listing view recording -------------------------------------------

    public function test_opening_a_listing_records_a_view(): void
    {
        $listing = Listing::factory()->create();

        $this->withHeaders(['X-Platform' => 'web', 'X-Visitor-Id' => 'v-1'])
            ->getJson("/api/listings/{$listing->id}")
            ->assertOk();

        $this->assertDatabaseHas('metric_events', [
            'type' => MetricEvent::TYPE_LISTING_VIEW,
            'listing_id' => $listing->id,
            'visitor_id' => 'v-1',
            'platform' => 'web',
        ]);
    }

    public function test_crawler_listing_opens_are_not_counted(): void
    {
        $listing = Listing::factory()->create();

        $this->withHeaders(['User-Agent' => 'python-requests/2.31.0'])
            ->getJson("/api/listings/{$listing->id}")
            ->assertOk();

        $this->assertDatabaseCount('metric_events', 0);
    }

    public function test_owner_and_admin_opens_are_not_counted(): void
    {
        $listing = Listing::factory()->create();

        Sanctum::actingAs($listing->provider);
        $this->getJson("/api/listings/{$listing->id}")->assertOk();

        Sanctum::actingAs($this->admin());
        $this->getJson("/api/listings/{$listing->id}")->assertOk();

        $this->assertDatabaseCount('metric_events', 0);
    }

    // ---- admin traffic ----------------------------------------------------

    public function test_traffic_requires_an_admin(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/stats/traffic')->assertForbidden();
    }

    public function test_traffic_buckets_an_anchored_month_with_prev_totals(): void
    {
        // Last year's June is fully in the past whenever the suite runs.
        // Baku is UTC+4; noon UTC is unambiguously the same local day.
        $june = fn (int $day) => now()->setDate(now()->year - 1, 6, $day)->setTime(12, 0);
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'a', 'platform' => 'web', 'created_at' => $june(14)]);
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'b', 'platform' => 'lp', 'created_at' => $june(15)]);
        MetricEvent::create(['type' => 'listing_view', 'visitor_id' => 'b', 'platform' => 'lp', 'created_at' => $june(15)]);
        // Previous month: must land in `prev`, not the series.
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'c', 'platform' => 'mobile', 'created_at' => $june(15)->subMonth()]);

        Sanctum::actingAs($this->admin());
        $year = now()->year - 1;
        $res = $this->getJson("/api/admin/stats/traffic?granularity=day&date={$year}-06-15")
            ->assertOk()
            ->assertJsonPath('granularity', 'day')
            ->json();

        $this->assertCount(30, $res['series']); // June, fully in the past
        $this->assertSame(2, array_sum(array_column($res['series'], 'visits')));
        $this->assertSame(2, $res['totals']['visits']);
        $this->assertSame(1, $res['totals']['listing_views']);
        $this->assertSame(1, $res['prev']['visits']);
        $this->assertSame(1, $res['by_platform']['web']);
        $this->assertSame("{$year}-06-01", $res['period']['start']);
        $this->assertSame("{$year}-05-31", $res['period']['prev_date']);
        $this->assertSame("{$year}-07-01", $res['period']['next_date']);
        $this->assertTrue($res['period']['has_next']);
    }

    public function test_live_visitors_are_split_by_platform(): void
    {
        MetricEvent::create(['type' => 'heartbeat', 'visitor_id' => 'm1', 'platform' => 'mobile', 'created_at' => now()]);
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'w1', 'platform' => 'web', 'created_at' => now()->subMinute()]);
        // Same mobile device twice = still one live visitor.
        MetricEvent::create(['type' => 'heartbeat', 'visitor_id' => 'm1', 'platform' => 'mobile', 'created_at' => now()->subMinutes(2)]);
        // Too old to be live.
        MetricEvent::create(['type' => 'heartbeat', 'visitor_id' => 'x', 'platform' => 'lp', 'created_at' => now()->subMinutes(20)]);

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/admin/stats/traffic')
            ->assertOk()
            ->assertJsonPath('live.total', 2)
            ->assertJsonPath('live.by_platform.mobile', 1)
            ->assertJsonPath('live.by_platform.web', 1);
    }

    public function test_traffic_rejects_a_bad_granularity(): void
    {
        Sanctum::actingAs($this->admin());
        $this->getJson('/api/admin/stats/traffic?granularity=minute')->assertUnprocessable();
    }

    public function test_a_custom_date_range_is_charted_inclusively(): void
    {
        $year = now()->year - 1;
        $at = fn (string $d) => now()->parse("{$d} 12:00");
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'in1', 'platform' => 'web', 'created_at' => $at("{$year}-03-10")]);
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'in2', 'platform' => 'web', 'created_at' => $at("{$year}-03-12")]); // last day, inclusive
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'out', 'platform' => 'web', 'created_at' => $at("{$year}-03-13")]);

        Sanctum::actingAs($this->admin());
        $res = $this->getJson("/api/admin/stats/traffic?from={$year}-03-10&to={$year}-03-12")
            ->assertOk()
            ->assertJsonPath('period.custom', true)
            ->assertJsonPath('period.has_next', false)
            ->json();

        $this->assertSame(2, $res['totals']['visits']);
        $this->assertCount(3, $res['series']); // 3 daily buckets
        $this->assertSame("{$year}-03-10", $res['period']['start']);
        $this->assertSame("{$year}-03-12", $res['period']['end']);
    }

    public function test_a_long_custom_range_buckets_by_month(): void
    {
        Sanctum::actingAs($this->admin());
        $year = now()->year - 1;
        $res = $this->getJson("/api/admin/stats/traffic?from={$year}-01-01&to={$year}-12-31")->assertOk()->json();
        $this->assertSame('month', $res['granularity']);
        $this->assertCount(12, $res['series']);
    }

    public function test_a_reversed_custom_range_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());
        $this->getJson('/api/admin/stats/traffic?from=2026-03-10&to=2026-03-01')->assertUnprocessable();
        // `to` without `from` is incomplete.
        $this->getJson('/api/admin/stats/traffic?to=2026-03-01')->assertUnprocessable();
    }

    public function test_an_anchored_past_day_returns_24_hour_buckets(): void
    {
        Sanctum::actingAs($this->admin());
        $date = now()->subDays(10)->format('Y-m-d');
        $res = $this->getJson("/api/admin/stats/traffic?granularity=hour&date={$date}")->assertOk()->json();
        $this->assertCount(24, $res['series']);
        $this->assertTrue($res['period']['has_next']);
    }

    public function test_the_current_period_has_no_next(): void
    {
        Sanctum::actingAs($this->admin());
        $res = $this->getJson('/api/admin/stats/traffic?granularity=hour')->assertOk()->json();
        $this->assertFalse($res['period']['has_next']);
        // Today is partial: buckets stop at the current hour.
        $this->assertLessThanOrEqual(24, count($res['series']));
    }

    // ---- admin visitor log ------------------------------------------------

    public function test_the_visitor_log_describes_the_client_and_its_activity(): void
    {
        $whatsapp = 'Mozilla/5.0 (Linux; Android 14; SM-A235F Build/UP1A; wv) AppleWebKit/537.36 Chrome/131 Mobile Safari/537.36';
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'shared', 'platform' => 'web', 'user_agent' => $whatsapp, 'created_at' => now()->subMinutes(10)]);
        // Same visitor, 4 minutes later: dwell + a listing opened.
        MetricEvent::create(['type' => 'listing_view', 'visitor_id' => 'shared', 'platform' => 'web', 'created_at' => now()->subMinutes(8)]);
        MetricEvent::create(['type' => 'heartbeat', 'visitor_id' => 'shared', 'platform' => 'web', 'created_at' => now()->subMinutes(6)]);

        Sanctum::actingAs($this->admin());
        $res = $this->getJson('/api/admin/stats/visitors')->assertOk()->json();

        $this->assertCount(1, $res['data']); // heartbeats/views are not sessions
        $row = $res['data'][0];
        $this->assertSame('web', $row['platform']);
        $this->assertSame('SM-A235F', $row['device']);
        $this->assertSame('Android 14', $row['os']);
        $this->assertTrue($row['in_app']); // opened from WhatsApp
        $this->assertSame(1, $row['listing_views']);
        $this->assertEqualsWithDelta(240, $row['stayed_seconds'], 5);
    }

    public function test_the_visitor_log_filters_by_date_and_platform(): void
    {
        $year = now()->year - 1;
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'a', 'platform' => 'web', 'created_at' => now()->parse("{$year}-05-10 12:00")]);
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'b', 'platform' => 'lp', 'created_at' => now()->parse("{$year}-05-10 12:00")]);
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'c', 'platform' => 'web', 'created_at' => now()->parse("{$year}-06-10 12:00")]);

        Sanctum::actingAs($this->admin());

        $this->getJson("/api/admin/stats/visitors?from={$year}-05-01&to={$year}-05-31")
            ->assertOk()->assertJsonPath('meta.total', 2);

        $this->getJson("/api/admin/stats/visitors?from={$year}-05-01&to={$year}-05-31&platform=web")
            ->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_the_visitor_log_requires_an_admin(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/stats/visitors')->assertForbidden();
    }

    // ---- admin per-listing stats ------------------------------------------

    public function test_listing_stats_report_views_orders_and_conversion(): void
    {
        $hot = Listing::factory()->create(['title' => 'Traktor']);
        $cold = Listing::factory()->create(['title' => 'Kombayn']);

        foreach (range(1, 4) as $i) {
            MetricEvent::create(['type' => 'listing_view', 'listing_id' => $hot->id, 'visitor_id' => "v$i", 'created_at' => now()]);
        }
        MetricEvent::create(['type' => 'listing_view', 'listing_id' => $cold->id, 'visitor_id' => 'v9', 'created_at' => now()]);

        Booking::factory()->create(['listing_id' => $hot->id]);
        Booking::factory()->completed()->create(['listing_id' => $hot->id]);

        Sanctum::actingAs($this->admin());
        $res = $this->getJson('/api/admin/stats/listings')->assertOk()->json();

        $first = $res['data'][0];
        $this->assertSame($hot->id, $first['id']);
        $this->assertSame(4, $first['views']);
        $this->assertSame(2, $first['orders']);
        $this->assertSame(1, $first['completed']);
        $this->assertSame(0.5, $first['conversion']);

        $second = $res['data'][1];
        $this->assertSame($cold->id, $second['id']);
        $this->assertSame(0, $second['orders']);
        $this->assertEquals(0, $second['conversion']);
    }

    public function test_listing_stats_can_sort_by_orders_and_filter_by_window(): void
    {
        $old = Listing::factory()->create(['title' => 'Köhnə']);
        $new = Listing::factory()->create(['title' => 'Yeni']);

        // Old listing: activity 40 days ago; new one: activity today.
        MetricEvent::create(['type' => 'listing_view', 'listing_id' => $old->id, 'visitor_id' => 'x', 'created_at' => now()->subDays(40)]);
        Booking::factory()->create(['listing_id' => $old->id, 'created_at' => now()->subDays(40)]);
        Booking::factory()->create(['listing_id' => $old->id, 'created_at' => now()->subDays(40)]);
        MetricEvent::create(['type' => 'listing_view', 'listing_id' => $new->id, 'visitor_id' => 'y', 'created_at' => now()]);
        Booking::factory()->create(['listing_id' => $new->id]);

        Sanctum::actingAs($this->admin());

        // All-time, sorted by orders: the old listing wins.
        $res = $this->getJson('/api/admin/stats/listings?sort=orders')->assertOk()->json();
        $this->assertSame($old->id, $res['data'][0]['id']);

        // Last 30 days: the old listing's activity falls out of the window.
        $res = $this->getJson('/api/admin/stats/listings?days=30&sort=orders')->assertOk()->json();
        $this->assertSame($new->id, $res['data'][0]['id']);
        $byId = collect($res['data'])->keyBy('id');
        $this->assertSame(0, $byId[$old->id]['views']);
        $this->assertSame(0, $byId[$old->id]['orders']);
    }

    public function test_listing_stats_require_an_admin(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/admin/stats/listings')->assertForbidden();
    }

    /**
     * The report filtered to our own listings. Once the catalogue became mostly
     * imported, and every native demo listing was purged, it showed nothing at
     * all - which read as "views stopped working".
     */
    public function test_imported_listings_appear_in_the_views_report(): void
    {
        $admin = User::factory()->create(['phone_verified_at' => now()]);
        $admin->assignRole('admin');
        $imported = Listing::factory()->goods()->external()->create(['title' => 'Traktor']);

        foreach (['a', 'a', 'b'] as $visitor) {
            MetricEvent::create([
                'type' => MetricEvent::TYPE_LISTING_VIEW,
                'listing_id' => $imported->id,
                'visitor_id' => $visitor,
                'created_at' => now(),
            ]);
        }

        $row = collect($this->actingAs($admin)->getJson('/api/admin/stats/listings')->assertOk()->json('data'))
            ->firstWhere('id', $imported->id);

        $this->assertNotNull($row, 'an imported listing must show up in the views report');
        // Three opens, two people: the pair together is what makes views readable.
        $this->assertSame(3, $row['views']);
        $this->assertSame(2, $row['viewers']);
        // No seller and no order path, so no conversion to claim.
        $this->assertNull($row['conversion'] ?? null);
    }
}
