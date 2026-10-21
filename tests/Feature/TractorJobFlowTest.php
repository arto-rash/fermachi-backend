<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\User;
use App\Notifications\TractorJobNotification;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tractor jobs (FLOWS.md "Traktor işi"): a farmer posts a job at the work's
 * typical price, every tractor owner sees it, and the first one in reach to
 * take it gets it and drives it.
 */
class TractorJobFlowTest extends TestCase
{
    use RefreshDatabase;

    protected User $farmer;

    protected Farm $farm;

    protected Category $sum;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        config(['marketplace.tractor.enabled' => true]);
        Notification::fake();

        $this->farmer = $this->member();
        // Ganja.
        $this->farm = Farm::factory()->create(['user_id' => $this->farmer->id, 'latitude' => 40.6828, 'longitude' => 46.3606, 'size_hectares' => 12.5]);
        $this->sum = Category::where('slug', 'primary-ploughing')->firstOrFail();
    }

    private function member(array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['phone_verified_at' => now()]);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    /** An approved owner with a tractor based at (lat, lng) doing $work at $rate. */
    private function owner(float $lat, float $lng, ?string $work = 'primary-ploughing', ?float $rate = 65, int $radius = 50, string $status = 'approved'): array
    {
        $owner = $this->member(['is_tractor_owner' => true, 'owner_status' => $status]);
        $tractor = Equipment::factory()->create([
            'user_id' => $owner->id, 'category_id' => Category::where('slug', 'tractor')->value('id'),
            'base_lat' => $lat, 'base_lng' => $lng, 'service_radius_km' => $radius,
        ]);
        if ($work) {
            $tractor->functions()->attach(Category::where('slug', $work)->value('id'), ['price_per_ha' => $rate]);
        }

        return [$owner, $tractor];
    }

    public function test_the_catalogue_counts_recent_jobs_and_knows_the_season(): void
    {
        $this->travelTo(now('Asia/Baku')->setDate(2026, 10, 12));
        $old = $this->postJob();
        $this->postJob();
        // Older than 90 days: not "recent" any more.
        Booking::whereKey($old)->update(['created_at' => now()->subDays(100)]);

        $sum = collect($this->getJson('/api/tractor-services')->assertOk()->json('data'))->firstWhere('slug', 'primary-ploughing');
        $this->assertSame(1, $sum['orders_last_90d']);
        $this->assertSame([3, 4, 9, 10, 11], $sum['season_months']);
        $this->assertTrue($sum['in_season']);
        $this->assertSame('Şumlama', $sum['parent_name']);
        $this->assertNull($sum['image_url']);
        $cotton = collect($this->getJson('/api/tractor-services')->json('data'))->firstWhere('slug', 'cotton-sowing');
        $this->assertFalse($cotton['in_season']);
        $this->assertSame(0, $cotton['orders_last_90d']);
    }

    private function postJob(array $overrides = []): int
    {
        Sanctum::actingAs($this->farmer);

        return $this->postJson('/api/tractor-jobs', $overrides + [
            'category_id' => $this->sum->id,
            'farm_id' => $this->farm->id,
            'window_start' => now()->addMonth()->toDateString(),
            'window_end' => now()->addMonth()->addDays(14)->toDateString(),
            'price_min_per_ha' => 55,
            'price_max_per_ha' => 70,
        ])->assertCreated()->json('data.id');
    }

    private function take(User $owner, int $jobId): TestResponse
    {
        Sanctum::actingAs($owner);

        return $this->postJson("/api/tractor-jobs/{$jobId}/take");
    }

    public function test_posting_is_closed_until_the_switch_is_on(): void
    {
        config(['marketplace.tractor.enabled' => false]);
        Sanctum::actingAs($this->farmer);
        $this->postJson('/api/tractor-jobs', ['category_id' => $this->sum->id])->assertForbidden();
    }

    public function test_a_job_takes_the_farm_area_and_respects_the_window_limits(): void
    {
        $id = $this->postJob();
        $job = Booking::find($id);
        $this->assertSame('tractor_job', $job->kind->value);
        $this->assertStringStartsWith('TJ-', $job->reference);
        $this->assertSame('12.50', $job->estimated_hectares);
        $this->assertSame(40.6828, (float) $job->location_lat);

        $this->getJson("/api/bookings/{$id}")->assertOk()
            ->assertJsonPath('data.stage', 'open')
            ->assertJsonPath('data.reference_price_per_ha', 67)
            // The price is fixed when ordering: the typical one, 67 × 12.5 ha.
            ->assertJsonPath('data.offered_price_per_ha', 67)
            ->assertJsonPath('data.offered_total', 837.5)
            ->assertJsonPath('data.my_role', 'customer');

        // A window longer than 60 days, or in the past, is refused.
        $this->postJson('/api/tractor-jobs', ['category_id' => $this->sum->id, 'farm_id' => $this->farm->id,
            'window_start' => now()->addDay()->toDateString(), 'window_end' => now()->addDays(80)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('window_end');
        $this->postJson('/api/tractor-jobs', ['category_id' => $this->sum->id, 'farm_id' => $this->farm->id,
            'window_start' => now()->subDay()->toDateString(), 'window_end' => now()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('window_start');
    }

    public function test_tractor_work_requests_move_to_the_tractor_flow(): void
    {
        Sanctum::actingAs($this->farmer);
        $request = fn (string $slug) => $this->postJson('/api/bookings', [
            'category_id' => Category::where('slug', $slug)->value('id'),
            'farm_id' => $this->farm->id,
            'scheduled_for' => now()->addDays(5)->toIso8601String(),
        ]);

        // The categories say which way they go.
        $cats = collect($this->getJson('/api/categories')->json('data'));
        $flat = $cats->flatMap(fn ($c) => [$c, ...($c['children'] ?? [])])->keyBy('slug');
        $this->assertTrue($flat['plowing']['tractor_work']);
        $this->assertFalse($flat['spraying']['tractor_work']); // drones spray too
        $this->assertFalse($flat['transport']['tractor_work']);

        $request('plowing')->assertUnprocessable()->assertJsonPath('errors.code.0', 'tractor_use_new_flow');
        $request('primary-ploughing')->assertUnprocessable();
        $request('spraying')->assertCreated();

        // Until the tractor side opens, the old way still works.
        config(['marketplace.tractor.enabled' => false]);
        $request('plowing')->assertCreated();
    }

    public function test_tractor_jobs_are_not_open_requests(): void
    {
        $id = $this->postJob();
        [$owner] = $this->owner(40.70, 46.40);
        Sanctum::actingAs($owner);

        $this->getJson('/api/requests/open')->assertOk()->assertJsonMissing(['id' => $id]);
        $this->patchJson("/api/bookings/{$id}/claim")->assertForbidden();
        $this->getJson('/api/tractor-jobs/nearby')->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.can_take', true)
            ->assertJsonPath('data.0.matching_equipment.0.free', true);
    }

    public function test_only_nearby_capable_approved_tractor_owners_are_told(): void
    {
        [$near] = $this->owner(40.70, 46.40);
        [$legacy] = $this->owner(40.69, 46.37, 'plowing', null);
        // Their own rate doesn't matter any more: the price is the farmer's.
        [$pricey] = $this->owner(40.70, 46.40, rate: 120);
        [$far] = $this->owner(40.41, 49.87); // Baku, ~300 km
        [$pending] = $this->owner(40.70, 46.40, status: 'pending');
        [$wrongWork] = $this->owner(40.70, 46.40, 'harrow');
        // Signed up as a driver, approved, with a tractor: the same tractor side.
        [$driver, $driverTractor] = $this->owner(40.70, 46.40);
        $driver->forceFill(['is_tractor_owner' => false, 'owner_status' => 'none', 'is_operator' => true, 'operator_status' => 'approved'])->save();

        $this->postJob();

        Notification::assertSentTo([$near, $legacy, $pricey, $driver], TractorJobNotification::class, fn ($n) => $n->type === 'tractor_job_nearby');
        Notification::assertNotSentTo([$far, $pending, $wrongWork, $this->farmer], TractorJobNotification::class);
    }

    public function test_every_open_job_is_listed_with_why_it_cannot_be_taken(): void
    {
        $id = $this->postJob();
        [$near] = $this->owner(40.70, 46.40);
        [$far] = $this->owner(40.41, 49.87, radius: 40); // Baku, ~300 km
        [$wrongWork] = $this->owner(40.70, 46.40, 'second-ploughing');
        [$pending] = $this->owner(40.70, 46.40, status: 'pending');
        $noTractor = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved', 'home_lat' => 40.41, 'home_lng' => 49.87]);

        $row = function (User $u) use ($id) {
            Sanctum::actingAs($u);

            return collect($this->getJson('/api/tractor-jobs/nearby')->assertOk()->json('data'))->firstWhere('id', $id);
        };
        $this->assertTrue($row($near)['can_take']);
        $this->assertNull($row($near)['cannot_take_reason']);

        $farRow = $row($far);
        $this->assertFalse($farRow['can_take']);
        $this->assertSame('too_far', $farRow['cannot_take_reason']);
        $this->assertSame(40, $farRow['reach_km']);
        $this->assertGreaterThan(250, $farRow['distance_km']);

        $this->assertSame('work_not_done', $row($wrongWork)['cannot_take_reason']);
        $this->assertSame('not_approved', $row($pending)['cannot_take_reason']);
        $this->assertSame('no_tractor', $row($noTractor)['cannot_take_reason']);
        $this->assertGreaterThan(250, $row($noTractor)['distance_km']);

        // Farmers don't get the feed; anyone on the tractor side can open the job.
        Sanctum::actingAs($this->member());
        $this->getJson('/api/tractor-jobs/nearby')->assertForbidden();
        $this->getJson("/api/bookings/{$id}")->assertForbidden();
        Sanctum::actingAs($far);
        $this->getJson("/api/bookings/{$id}")->assertOk()
            ->assertJsonPath('data.stage', 'open')
            ->assertJsonPath('data.can_take', false)
            ->assertJsonPath('data.cannot_take_reason', 'too_far');
        Sanctum::actingAs($near);
        $this->getJson("/api/bookings/{$id}")->assertOk()->assertJsonPath('data.can_take', true);
    }

    public function test_nearby_names_the_works_in_reach_that_no_tractor_does(): void
    {
        $id = $this->postJob();
        // In reach, but the tractor does second ploughing, not the job's first.
        [$owner] = $this->owner(40.70, 46.40, 'second-ploughing');
        // Far away: its jobs are not "in reach", so nothing to suggest.
        [$far] = $this->owner(38.75, 48.85, 'second-ploughing');

        Sanctum::actingAs($owner);
        $this->getJson('/api/tractor-jobs/nearby')->assertOk()
            ->assertJsonPath('data.0.can_take', false)
            ->assertJsonPath('meta.missed_works.0.id', $this->sum->id)
            ->assertJsonPath('meta.missed_works.0.jobs', 1);

        Sanctum::actingAs($far);
        $this->getJson('/api/tractor-jobs/nearby')->assertOk()->assertJsonPath('meta.missed_works', []);

        // Once the tractor does the work, it can take the job and nothing is missed.
        Equipment::where('user_id', $owner->id)->first()->functions()->attach($this->sum->id, ['price_per_ha' => 60]);
        Sanctum::actingAs($owner);
        $this->getJson('/api/tractor-jobs/nearby')->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.can_take', true)
            ->assertJsonPath('meta.missed_works', []);
    }

    public function test_the_first_owner_to_take_a_job_gets_it(): void
    {
        $id = $this->postJob();
        [$a, $ta] = $this->owner(40.70, 46.40);
        [$b] = $this->owner(40.69, 46.37);
        [$far] = $this->owner(40.41, 49.87);
        [$pending] = $this->owner(40.70, 46.40, status: 'pending');

        $this->take($pending, $id)->assertForbidden();
        $this->take($far, $id)->assertUnprocessable()->assertJsonValidationErrors('equipment_id');
        Sanctum::actingAs($this->farmer);
        $this->postJson("/api/tractor-jobs/{$id}/take")->assertForbidden();

        // The farmer's price (67, the typical one), not the tractor's 65; the taker drives.
        $this->take($a, $id)->assertOk()
            ->assertJsonPath('data.stage', 'awaiting_funding')
            ->assertJsonPath('data.price_per_ha', 67)
            ->assertJsonPath('data.agreed_price', 837.5)
            ->assertJsonPath('data.provider.id', $a->id);

        $job = Booking::find($id);
        $this->assertSame(BookingStatus::Accepted, $job->status);
        $this->assertSame($ta->id, $job->equipment_id);
        $this->assertSame($a->id, $job->operator_id);
        $this->assertNotNull($job->conversation_id);
        $this->assertSame($job->window_start->toDateString(), $job->start_date->toDateString());
        $this->assertEquals($job->start_date->copy()->subDays(3)->toDateString(), $job->funding_due_at->setTimezone('Asia/Baku')->toDateString());
        Notification::assertSentTo($this->farmer, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_job_taken' && $n->params['name'] === $a->name);

        // Second come: already taken. The job is the taker's alone now.
        $this->take($b, $id)->assertStatus(409);
        $this->getJson("/api/bookings/{$id}")->assertForbidden();
    }

    public function test_taking_a_job_for_today_books_the_days_the_area_needs(): void
    {
        // İndi: the window is today only; 12.5 ha at 5 ha a day is three days.
        $today = now('Asia/Baku')->toDateString();
        $id = $this->postJob(['window_start' => $today, 'window_end' => $today]);
        [$owner, $tractor] = $this->owner(40.70, 46.40);
        $tractor->functions()->updateExistingPivot($this->sum->id, ['ha_per_day' => 5]);

        $this->take($owner, $id)->assertOk()
            ->assertJsonPath('data.start_date', $today)
            ->assertJsonPath('data.end_date', now('Asia/Baku')->addDays(2)->toDateString());

        // Short notice: half a day to pay, and the hourly sweep doesn't cancel it before then.
        $job = Booking::find($id);
        $this->assertTrue($job->funding_due_at->between(now()->addHours(11), now()->addHours(13)));
        $this->artisan('tractor-jobs:sweep')->assertSuccessful();
        $this->assertSame(BookingStatus::Accepted, $job->fresh()->status);
        $this->travel(13)->hours();
        $this->artisan('tractor-jobs:sweep')->assertSuccessful();
        $this->assertSame(BookingStatus::Cancelled, $job->fresh()->status);
    }

    public function test_a_tractor_cannot_be_booked_twice_on_the_same_days(): void
    {
        [$owner] = $this->owner(40.70, 46.40);
        $day = now()->addMonth()->toDateString();
        $first = $this->postJob(['window_start' => $day, 'window_end' => $day]);
        $second = $this->postJob(['window_start' => $day, 'window_end' => $day]);
        $wide = $this->postJob(['window_start' => $day, 'window_end' => now()->addMonth()->addDays(3)->toDateString()]);

        $this->take($owner, $first)->assertOk();
        // Its only day is taken: refused.
        $this->take($owner, $second)->assertUnprocessable()->assertJsonPath('errors.code.0', 'tractor_busy');
        // A wider window takes the next free day.
        $this->take($owner, $wide)->assertOk()->assertJsonPath('data.start_date', now()->addMonth()->addDay()->toDateString());
    }

    public function test_a_place_that_is_not_a_farm_keeps_the_field_drawn_for_it(): void
    {
        $field = ['type' => 'Polygon', 'coordinates' => [[[48.85, 38.75], [48.86, 38.75], [48.86, 38.76], [48.85, 38.76], [48.85, 38.75]]]];
        $id = $this->postJob(['farm_id' => null, 'location_lat' => 38.755, 'location_lng' => 48.855, 'location_address' => 'Lənkəran, kənd yolu', 'hectares' => 3.4, 'location_boundary' => $field]);

        $this->getJson("/api/bookings/{$id}", ['X-Locale' => 'az'])->assertOk()
            ->assertJsonPath('data.location.boundary', $field)
            ->assertJsonPath('data.location.address', 'Lənkəran, kənd yolu')
            ->assertJsonPath('data.location.region_label', 'Lənkəran');

        // A farm job shows the farm's own field.
        $this->farm->update(['boundary' => $field]);
        $farmJob = $this->postJob(['location_boundary' => ['type' => 'Polygon', 'coordinates' => [[[1, 1], [2, 2], [3, 3], [1, 1]]]]]);
        $this->getJson("/api/bookings/{$farmJob}")->assertJsonPath('data.location.boundary', $field);

        // Not a polygon: refused.
        $this->postJson('/api/tractor-jobs', ['category_id' => $this->sum->id, 'location_lat' => 38.7, 'location_lng' => 48.8, 'hectares' => 2,
            'window_start' => now()->addDay()->toDateString(), 'window_end' => now()->addDays(3)->toDateString(),
            'location_boundary' => ['type' => 'Point', 'coordinates' => [[[1, 1]]]]])
            ->assertUnprocessable()->assertJsonValidationErrors('location_boundary.type');
    }

    public function test_offers_are_switched_off(): void
    {
        $id = $this->postJob();
        [$owner, $tractor] = $this->owner(40.70, 46.40);
        Sanctum::actingAs($owner);
        $this->postJson("/api/tractor-jobs/{$id}/offers", ['equipment_id' => $tractor->id, 'price_per_ha' => 60])->assertNotFound();
        $this->getJson('/api/operator-invites')->assertNotFound();
    }
}
