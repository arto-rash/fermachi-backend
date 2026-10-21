<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\JobOffer;
use App\Models\User;
use App\Notifications\TractorJobNotification;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tractor jobs, phase 2 (FLOWS.md "Traktor işi"): a farmer posts a job, nearby
 * approved owners are told and send offers, the farmer accepts one.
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

    private function offer(User $owner, Equipment $tractor, int $jobId, array $overrides = []): int
    {
        Sanctum::actingAs($owner);
        $job = Booking::find($jobId);

        return $this->postJson("/api/tractor-jobs/{$jobId}/offers", $overrides + [
            'equipment_id' => $tractor->id,
            'price_per_ha' => 64,
            'start_date' => $job->window_start->copy()->addDays(2)->toDateString(),
            'end_date' => $job->window_start->copy()->addDays(3)->toDateString(),
        ])->assertCreated()->json('data.id');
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
            ->assertJsonPath('data.my_role', 'customer');

        // A window longer than 60 days, or in the past, is refused.
        $this->postJson('/api/tractor-jobs', ['category_id' => $this->sum->id, 'farm_id' => $this->farm->id,
            'window_start' => now()->addDay()->toDateString(), 'window_end' => now()->addDays(80)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('window_end');
        $this->postJson('/api/tractor-jobs', ['category_id' => $this->sum->id, 'farm_id' => $this->farm->id,
            'window_start' => now()->subDay()->toDateString(), 'window_end' => now()->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('window_start');
    }

    public function test_only_nearby_capable_approved_reasonably_priced_owners_are_told(): void
    {
        [$near] = $this->owner(40.70, 46.40);
        [$legacy] = $this->owner(40.69, 46.37, 'plowing', null);
        [$far] = $this->owner(40.41, 49.87); // Baku, ~300 km
        [$pending] = $this->owner(40.70, 46.40, status: 'pending');
        [$wrongWork] = $this->owner(40.70, 46.40, 'harrow');
        [$pricey] = $this->owner(40.70, 46.40, rate: 120); // over 70 × 1.25

        $this->postJob();

        Notification::assertSentTo([$near, $legacy], TractorJobNotification::class, fn ($n) => $n->type === 'tractor_job_nearby');
        Notification::assertNotSentTo([$far, $pending, $wrongWork, $pricey, $this->farmer], TractorJobNotification::class);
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
            ->assertJsonPath('data.0.matching_equipment.0.rate', 65)
            ->assertJsonPath('data.0.matching_equipment.0.free', true);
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
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.missed_works.0.id', $this->sum->id)
            ->assertJsonPath('meta.missed_works.0.jobs', 1);

        Sanctum::actingAs($far);
        $this->getJson('/api/tractor-jobs/nearby')->assertOk()->assertJsonPath('meta.missed_works', []);

        // Once the tractor does the work, the job shows and nothing is missed.
        Equipment::where('user_id', $owner->id)->first()->functions()->attach($this->sum->id, ['price_per_ha' => 60]);
        Sanctum::actingAs($owner);
        $this->getJson('/api/tractor-jobs/nearby')->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('meta.missed_works', []);
    }

    public function test_offers_are_checked(): void
    {
        $id = $this->postJob();
        [$owner, $tractor] = $this->owner(40.70, 46.40);
        [$farOwner, $farTractor] = $this->owner(40.41, 49.87);
        [$pending, $pendingTractor] = $this->owner(40.70, 46.40, status: 'pending');
        $job = Booking::find($id);

        Sanctum::actingAs($pending);
        $this->postJson("/api/tractor-jobs/{$id}/offers", ['equipment_id' => $pendingTractor->id, 'price_per_ha' => 60,
            'start_date' => $job->window_start->toDateString(), 'end_date' => $job->window_start->toDateString()])->assertForbidden();

        Sanctum::actingAs($farOwner);
        $this->postJson("/api/tractor-jobs/{$id}/offers", ['equipment_id' => $farTractor->id, 'price_per_ha' => 60,
            'start_date' => $job->window_start->toDateString(), 'end_date' => $job->window_start->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('equipment_id');

        Sanctum::actingAs($owner);
        $this->postJson("/api/tractor-jobs/{$id}/offers", ['equipment_id' => $tractor->id, 'price_per_ha' => 60,
            'start_date' => $job->window_end->copy()->addDay()->toDateString(), 'end_date' => $job->window_end->copy()->addDays(2)->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('start_date');

        $offerId = $this->offer($owner, $tractor, $id, ['price_per_ha' => 80]);
        Notification::assertSentTo($this->farmer, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_offer_received');
        // One pending offer per owner per job; change it instead.
        $this->postJson("/api/tractor-jobs/{$id}/offers", ['equipment_id' => $tractor->id, 'price_per_ha' => 60,
            'start_date' => $job->window_start->toDateString(), 'end_date' => $job->window_start->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('offer');

        // Above the farmer's 70 max: flagged, not blocked.
        Sanctum::actingAs($this->farmer);
        $this->getJson("/api/tractor-jobs/{$id}/offers")->assertOk()
            ->assertJsonPath('data.0.id', $offerId)
            ->assertJsonPath('data.0.outside_range', true)
            ->assertJsonPath('data.0.total_price', 1000);
    }

    public function test_accepting_an_offer_takes_its_terms_and_declines_the_rest(): void
    {
        $id = $this->postJob();
        [$a, $ta] = $this->owner(40.70, 46.40);
        [$b, $tb] = $this->owner(40.69, 46.37);
        $win = $this->offer($a, $ta, $id);
        $lose = $this->offer($b, $tb, $id, ['price_per_ha' => 66]);

        Sanctum::actingAs($b);
        $this->patchJson("/api/job-offers/{$win}/accept")->assertForbidden();

        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/job-offers/{$win}/accept")->assertOk()
            ->assertJsonPath('data.stage', 'needs_operator')
            ->assertJsonPath('data.price_per_ha', 64)
            ->assertJsonPath('data.agreed_price', 800)
            ->assertJsonPath('data.provider.id', $a->id);

        $job = Booking::find($id);
        $this->assertSame(BookingStatus::Accepted, $job->status);
        $this->assertSame($ta->id, $job->equipment_id);
        $this->assertNotNull($job->conversation_id);
        $this->assertSame(JobOffer::DECLINED, JobOffer::find($lose)->status);
        $this->assertEquals($job->start_date->copy()->subDays(3)->toDateString(), $job->funding_due_at->setTimezone('Asia/Baku')->toDateString());
        Notification::assertSentTo($a, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_offer_accepted');
        Notification::assertSentTo($b, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_offer_declined');

        // The list counts waiting offers (the farmer's "pick an offer" hint).
        $this->getJson('/api/bookings?kind=tractor_job')->assertJsonPath('data.0.offers_count', 0);

        // The plain booking endpoint shows the tractor too (the clients read it there).
        $this->getJson("/api/bookings/{$id}")->assertOk()->assertJsonPath('data.tractor.id', $ta->id);

        // Accepting again is refused.
        $this->patchJson("/api/job-offers/{$lose}/accept")->assertUnprocessable();
    }

    public function test_a_fitting_owner_can_open_an_open_job_but_others_cannot(): void
    {
        $id = $this->postJob();
        [$near, $tractor] = $this->owner(40.70, 46.40);
        [$far] = $this->owner(38.50, 48.80);
        $stranger = $this->member();

        // The nearby feed links here: the owner sees it with their tractors.
        Sanctum::actingAs($near);
        $this->getJson("/api/bookings/{$id}")->assertOk()
            ->assertJsonPath('data.stage', 'open')
            ->assertJsonPath('data.matching_equipment.0.id', $tractor->id)
            ->assertJsonPath('data.my_offer', null);

        Sanctum::actingAs($far);
        $this->getJson("/api/bookings/{$id}")->assertForbidden();
        Sanctum::actingAs($stranger);
        $this->getJson("/api/bookings/{$id}")->assertForbidden();

        // Once someone else's offer is taken, the job is theirs alone.
        [$winner, $wt] = $this->owner(40.69, 46.37);
        $win = $this->offer($winner, $wt, $id);
        $this->offer($near, $tractor, $id, ['price_per_ha' => 66]);
        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/job-offers/{$win}/accept")->assertOk();
        Sanctum::actingAs($near);
        $this->getJson("/api/bookings/{$id}")->assertForbidden();
    }

    public function test_a_tractor_cannot_be_booked_twice_on_the_same_days(): void
    {
        [$owner, $tractor] = $this->owner(40.70, 46.40);
        $first = $this->postJob();
        $second = $this->postJob();
        $o1 = $this->offer($owner, $tractor, $first);
        $o2 = $this->offer($owner, $tractor, $second);

        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/job-offers/{$o1}/accept")->assertOk();
        // Same days on the same tractor: the second can't be accepted…
        $this->patchJson("/api/job-offers/{$o2}/accept")->assertUnprocessable()->assertJsonPath('errors.code.0', 'tractor_busy');
        // …nor can the owner offer it again for those days.
        $third = $this->postJob();
        Sanctum::actingAs($owner);
        $job = Booking::find($third);
        $this->postJson("/api/tractor-jobs/{$third}/offers", ['equipment_id' => $tractor->id, 'price_per_ha' => 60,
            'start_date' => $job->window_start->copy()->addDays(2)->toDateString(), 'end_date' => $job->window_start->copy()->addDays(2)->toDateString()])
            ->assertUnprocessable()->assertJsonPath('errors.code.0', 'tractor_busy');

        // But the tractor is still offerable there: other days are free, and
        // the owner sees which ones are taken.
        $mine = collect($this->getJson('/api/tractor-jobs/nearby')->json('data'))->firstWhere('id', $third)['matching_equipment'][0];
        $this->assertTrue($mine['free']);
        $taken = Booking::find($first);
        $this->assertSame([['start' => $taken->start_date->toDateString(), 'end' => $taken->end_date->toDateString()]], $mine['busy']);
        $this->postJson("/api/tractor-jobs/{$third}/offers", ['equipment_id' => $tractor->id, 'price_per_ha' => 60,
            'start_date' => $job->window_start->copy()->addDays(6)->toDateString(), 'end_date' => $job->window_start->copy()->addDays(6)->toDateString()])
            ->assertCreated();
    }

    public function test_dates_move_by_mutual_consent(): void
    {
        $id = $this->postJob();
        [$owner, $tractor] = $this->owner(40.70, 46.40);
        $offer = $this->offer($owner, $tractor, $id);
        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/job-offers/{$offer}/accept")->assertOk();
        $job = Booking::find($id);
        $newStart = $job->window_start->copy()->addDays(8)->toDateString();

        Sanctum::actingAs($owner);
        $this->patchJson("/api/tractor-jobs/{$id}/propose-dates", ['start_date' => $newStart, 'end_date' => $newStart])
            ->assertOk()->assertJsonPath('data.proposed_start_date', $newStart);
        // The proposer can't agree to their own proposal.
        $this->patchJson("/api/tractor-jobs/{$id}/agree-dates")->assertForbidden();

        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/tractor-jobs/{$id}/agree-dates")->assertOk()
            ->assertJsonPath('data.start_date', $newStart)
            ->assertJsonPath('data.proposed_start_date', null);
        // Price stays fixed on tractor jobs.
        $this->patchJson("/api/bookings/{$id}/propose-price", ['price' => 1])->assertForbidden();
    }
}
