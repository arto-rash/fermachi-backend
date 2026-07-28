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

    public function test_traffic_buckets_visits_by_day_and_counts_live(): void
    {
        // Two visits yesterday, one visit + a live heartbeat now.
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'a', 'platform' => 'web', 'created_at' => now()->subDay()]);
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'b', 'platform' => 'lp', 'created_at' => now()->subDay()]);
        MetricEvent::create(['type' => 'visit', 'visitor_id' => 'c', 'platform' => 'mobile', 'created_at' => now()->subMinute()]);
        MetricEvent::create(['type' => 'heartbeat', 'visitor_id' => 'c', 'platform' => 'mobile', 'created_at' => now()]);

        Sanctum::actingAs($this->admin());
        $res = $this->getJson('/api/admin/stats/traffic?granularity=day')
            ->assertOk()
            ->assertJsonPath('granularity', 'day')
            ->assertJsonPath('live', 1)
            ->json();

        $this->assertCount(30, $res['series']);
        $this->assertSame(3, array_sum(array_column($res['series'], 'visits')));
        $this->assertSame(1, $res['totals']['today']);
        $this->assertSame(3, $res['totals']['last_7d']);
        $this->assertSame(1, $res['by_platform']['web']);
    }

    public function test_traffic_rejects_a_bad_granularity(): void
    {
        Sanctum::actingAs($this->admin());
        $this->getJson('/api/admin/stats/traffic?granularity=minute')->assertUnprocessable();
    }

    public function test_hourly_traffic_returns_24_buckets(): void
    {
        Sanctum::actingAs($this->admin());
        $res = $this->getJson('/api/admin/stats/traffic?granularity=hour')->assertOk()->json();
        $this->assertCount(24, $res['series']);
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
}
