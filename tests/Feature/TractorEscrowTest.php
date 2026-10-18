<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\OperatorProfile;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\TractorJobNotification;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tractor jobs, phase 4 (FLOWS.md "Traktor işi" → Money): escrow once the
 * operator is set, start on the first work day, billing on the hectares
 * actually worked (capped at what was paid), the three-way split, cancels,
 * an owner backing out, and reviews for both the owner and the operator.
 *
 * The job: 12.5 ha of şum at 64 ₼/ha = 800 ₼, operator paid 8 ₼/ha.
 */
class TractorEscrowTest extends TestCase
{
    use RefreshDatabase;

    protected User $farmer;

    protected User $owner;

    protected User $operator;

    protected Equipment $tractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        config(['marketplace.tractor.enabled' => true]);
        Notification::fake();

        $type = Category::where('slug', 'tractor')->value('id');
        $this->farmer = $this->member();
        Farm::factory()->create(['user_id' => $this->farmer->id, 'latitude' => 40.6828, 'longitude' => 46.3606, 'size_hectares' => 12.5]);
        $this->owner = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved']);
        $this->tractor = Equipment::factory()->create([
            'user_id' => $this->owner->id, 'category_id' => $type,
            'base_lat' => 40.70, 'base_lng' => 46.40, 'service_radius_km' => 50,
        ]);
        $this->tractor->functions()->attach(Category::where('slug', 'primary-ploughing')->value('id'), ['price_per_ha' => 64]);
        $this->operator = $this->member(['is_operator' => true, 'operator_status' => 'approved']);
        OperatorProfile::create(['user_id' => $this->operator->id, 'home_lat' => 40.69, 'home_lng' => 46.37, 'radius_km' => 50, 'is_available' => true])
            ->machineTypes()->attach($type);
    }

    private function member(array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['phone_verified_at' => now()]);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    /** Posted, offered, accepted; with the operator hired unless told not to. */
    private function job(int $startInDays = 30, bool $hire = true, bool $selfOperated = false): Booking
    {
        Sanctum::actingAs($this->farmer);
        $start = now('Asia/Baku')->addDays($startInDays)->toDateString();
        $id = $this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => Farm::where('user_id', $this->farmer->id)->value('id'),
            'window_start' => $start,
            'window_end' => now('Asia/Baku')->addDays($startInDays + 10)->toDateString(),
            'price_min_per_ha' => 55, 'price_max_per_ha' => 70,
        ])->assertCreated()->json('data.id');

        if ($selfOperated) {
            $this->owner->forceFill(['is_operator' => true, 'operator_status' => 'approved'])->save();
        }
        Sanctum::actingAs($this->owner);
        $offer = $this->postJson("/api/tractor-jobs/{$id}/offers", [
            'equipment_id' => $this->tractor->id, 'price_per_ha' => 64,
            'start_date' => $start, 'end_date' => $start, 'self_operated' => $selfOperated,
        ])->assertCreated()->json('data.id');
        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/job-offers/{$offer}/accept")->assertOk();

        if ($hire && ! $selfOperated) {
            Sanctum::actingAs($this->owner);
            $invite = $this->postJson("/api/tractor-jobs/{$id}/invites", ['operator_id' => $this->operator->id, 'rate_per_ha' => 8])->assertCreated()->json('data.id');
            Sanctum::actingAs($this->operator);
            $this->patchJson("/api/operator-invites/{$invite}/accept")->assertOk();
        }

        return Booking::findOrFail($id);
    }

    private function pay(Booking $job): Payment
    {
        Sanctum::actingAs($this->farmer);
        $id = $this->postJson("/api/bookings/{$job->id}/payments", ['amount' => 800, 'method' => 'card'])->assertCreated()->json('data.id');

        return Payment::findOrFail($id);
    }

    /** Pay, reach the first work day, start, mark done with $actual ha. */
    private function work(Booking $job, float $actual, ?User $by = null): void
    {
        $this->pay($job);
        $this->travelTo(Carbon::parse($job->start_date->toDateString().' 09:00', 'Asia/Baku'));
        Sanctum::actingAs($by ?? $this->operator);
        $this->patchJson("/api/bookings/{$job->id}/start")->assertOk();
        $this->patchJson("/api/bookings/{$job->id}/complete", ['actual_hectares' => $actual])->assertOk();
        Notification::assertSentTo($this->farmer, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_done');
        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/bookings/{$job->id}/confirm-done")->assertOk();
    }

    public function test_a_job_is_paid_by_card_only(): void
    {
        $job = $this->job();
        Sanctum::actingAs($this->farmer);
        foreach (['cash', 'mobile_money', 'bank_transfer'] as $method) {
            $this->postJson("/api/bookings/{$job->id}/payments", ['amount' => 800, 'method' => $method])
                ->assertUnprocessable();
        }
        $this->assertSame(0, Payment::where('booking_id', $job->id)->count());
        $this->pay($job);
        $this->getJson("/api/bookings/{$job->id}")->assertJsonPath('data.stage', 'ready');
    }

    public function test_a_job_without_a_price_range_gets_offers_with_suggested_days(): void
    {
        // 12.5 ha at 5 ha a day: three days, starting on the window's first.
        $this->tractor->functions()->updateExistingPivot(
            Category::where('slug', 'primary-ploughing')->value('id'), ['ha_per_day' => 5]
        );
        Sanctum::actingAs($this->farmer);
        $start = now('Asia/Baku')->addDays(5)->toDateString();
        $id = $this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => Farm::where('user_id', $this->farmer->id)->value('id'),
            'window_start' => $start,
            'window_end' => now('Asia/Baku')->addDays(11)->toDateString(),
        ])->assertCreated()->assertJsonPath('data.price_min_per_ha', null)->json('data.id');

        Sanctum::actingAs($this->owner);
        $tractor = collect($this->getJson('/api/tractor-jobs/nearby')->assertOk()->json('data'))
            ->firstWhere('id', $id)['matching_equipment'][0];
        $this->assertSame(3, $tractor['days_needed']);
        $this->assertSame($start, $tractor['suggested_start']);
        $this->assertSame(now('Asia/Baku')->addDays(7)->toDateString(), $tractor['suggested_end']);

        // The suggestion is a valid offer as it stands, and nothing is "outside the range".
        $this->postJson("/api/tractor-jobs/{$id}/offers", [
            'equipment_id' => $tractor['id'], 'price_per_ha' => $tractor['rate'],
            'start_date' => $tractor['suggested_start'], 'end_date' => $tractor['suggested_end'],
        ])->assertCreated()->assertJsonPath('data.outside_range', false);
    }

    public function test_funding_needs_an_operator_and_makes_the_job_ready(): void
    {
        $job = $this->job(hire: false);
        Sanctum::actingAs($this->farmer);
        $this->postJson("/api/bookings/{$job->id}/payments", ['amount' => 800, 'method' => 'card'])->assertForbidden();

        $job = $this->job(startInDays: 60);
        $payment = $this->pay($job);
        // The split is set aside up front: operator 100, commission 80, owner 620.
        $this->assertSame(PaymentStatus::Held, $payment->status);
        $this->assertEquals(100, (float) $payment->operator_payout_amount);
        $this->assertEquals(80, (float) $payment->commission_amount);
        $this->assertEquals(620, (float) $payment->payout_amount);
        $this->assertSame($this->operator->id, $payment->operator_id);

        $this->getJson("/api/bookings/{$job->id}")->assertJsonPath('data.stage', 'ready');
        Notification::assertSentTo([$this->owner, $this->operator], TractorJobNotification::class, fn ($n) => $n->type === 'tractor_funded');
        // Paid jobs share the operator's phone with the farmer.
        $this->getJson("/api/bookings/{$job->id}")->assertJsonPath('data.operator.phone', $this->operator->phone);
    }

    public function test_work_starts_on_its_first_day_and_settles_in_full(): void
    {
        $job = $this->job();
        $this->pay($job);

        // Not before the first work day, and never by the farmer.
        Sanctum::actingAs($this->operator);
        $this->patchJson("/api/bookings/{$job->id}/start")->assertForbidden();
        $this->travelTo(Carbon::parse($job->start_date->toDateString().' 07:00', 'Asia/Baku'));
        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/bookings/{$job->id}/start")->assertForbidden();
        Sanctum::actingAs($this->operator);
        $this->patchJson("/api/bookings/{$job->id}/start")->assertOk()->assertJsonPath('data.stage', 'in_progress');
        Notification::assertSentTo($this->farmer, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_started');

        // Done needs the hectares worked.
        $this->patchJson("/api/bookings/{$job->id}/complete", [])->assertUnprocessable();
        $this->patchJson("/api/bookings/{$job->id}/complete", ['actual_hectares' => 12.5])->assertOk()
            ->assertJsonPath('data.stage', 'awaiting_confirmation');

        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/bookings/{$job->id}/confirm-done")->assertOk()
            ->assertJsonPath('data.stage', 'completed')
            ->assertJsonPath('data.final_price', 800)
            ->assertJsonPath('data.billed_hectares', 12.5);

        $p = Payment::where('booking_id', $job->id)->first();
        $this->assertSame(PaymentStatus::Completed, $p->status);
        $this->assertEquals(620, (float) $p->payout_amount);
        $this->assertEquals(100, (float) $p->operator_payout_amount);
        $this->assertEquals(80, (float) $p->commission_amount);
        Notification::assertSentTo($this->owner, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_paid' && $n->params['amount'] === '620');
        Notification::assertSentTo($this->operator, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_paid' && $n->params['amount'] === '100');
    }

    public function test_fewer_hectares_than_paid_refunds_the_rest(): void
    {
        $job = $this->job();
        $this->work($job, 10);

        // 10 ha × 64 = 640 billed; 160 back. Split: commission 64, operator 80, owner 496.
        $p = Payment::where('booking_id', $job->id)->first();
        $this->assertSame(PaymentStatus::Completed, $p->status);
        $this->assertEquals(160, (float) $p->refunded_amount);
        $this->assertEquals(64, (float) $p->commission_amount);
        $this->assertEquals(80, (float) $p->operator_payout_amount);
        $this->assertEquals(496, (float) $p->payout_amount);
        $this->assertEquals(640, (float) $job->fresh()->final_price);
        Notification::assertSentTo($this->farmer, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_completed_refund' && $n->params['refund'] === '160');
    }

    public function test_more_hectares_than_paid_are_capped(): void
    {
        $job = $this->job();
        $this->work($job, 14);

        $this->assertEquals(800, (float) $job->fresh()->final_price);
        $p = Payment::where('booking_id', $job->id)->first();
        $this->assertEquals(0, (float) $p->refunded_amount);
        $this->assertEquals(100, (float) $p->operator_payout_amount);
    }

    public function test_an_owner_who_drives_keeps_the_operator_share(): void
    {
        $job = $this->job(selfOperated: true);
        $this->work($job, 12.5, $this->owner);

        $p = Payment::where('booking_id', $job->id)->first();
        $this->assertEquals(0, (float) $p->operator_payout_amount);
        $this->assertNull($p->operator_id);
        $this->assertEquals(720, (float) $p->payout_amount);
    }

    public function test_cancelling_is_free_early_and_costs_a_fee_late(): void
    {
        // A month out: free, and the escrow goes back.
        $early = $this->job();
        $p = $this->pay($early);
        $this->patchJson("/api/bookings/{$early->id}/cancel")->assertOk()->assertJsonPath('data.cancellation_fee', null);
        $this->assertSame(PaymentStatus::Refunded, $p->fresh()->status);
        Notification::assertSentTo([$this->owner, $this->operator], TractorJobNotification::class, fn ($n) => $n->type === 'tractor_cancelled');

        // Five days out (inside the 7-day window): 15% of 800.
        $late = $this->job(startInDays: 5);
        $this->pay($late);
        $this->patchJson("/api/bookings/{$late->id}/cancel")->assertOk()
            ->assertJsonPath('data.cancellation_fee', 120)
            // The fee goes to the owner, minus the 10% commission.
            ->assertJsonPath('data.provider_net', 108)
            ->assertJsonPath('data.commission_amount', 12);

        // The fee is paid on its own and settles at once: nothing for the operator.
        Sanctum::actingAs($this->farmer);
        $this->postJson("/api/bookings/{$late->id}/payments", ['amount' => 120, 'method' => 'card'])->assertCreated();
        $fee = Payment::where('booking_id', $late->id)->latest('id')->first();
        $this->assertSame(PaymentStatus::Completed, $fee->status);
        $this->assertEquals(108, (float) $fee->payout_amount);
        $this->assertEquals(12, (float) $fee->commission_amount);
        $this->assertEquals(0, (float) $fee->operator_payout_amount);
    }

    public function test_admin_stats_count_what_each_side_really_paid_and_got(): void
    {
        $this->work($this->job(), 10); // 640 billed, 160 back

        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Admin->value);
        Sanctum::actingAs($admin);
        $stats = fn (User $u) => $this->getJson("/api/admin/users/{$u->id}")->assertOk()->json('stats');
        $this->assertEquals(640, $stats($this->farmer)['spent']);
        $this->assertEquals(496, $stats($this->owner)['earned']);
        $this->assertEquals(80, $stats($this->operator)['earned']);
    }

    public function test_an_owner_backing_out_reopens_the_job(): void
    {
        $other = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved']);
        Equipment::factory()->create([
            'user_id' => $other->id, 'category_id' => Category::where('slug', 'tractor')->value('id'),
            'base_lat' => 40.68, 'base_lng' => 46.35, 'service_radius_km' => 50,
        ])->functions()->attach(Category::where('slug', 'primary-ploughing')->value('id'), ['price_per_ha' => 62]);

        $job = $this->job(startInDays: 5);
        $p = $this->pay($job);

        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/bookings/{$job->id}/withdraw")->assertOk()->assertJsonPath('data.stage', 'open');
        $job->refresh();
        $this->assertNull($job->provider_id);
        $this->assertNull($job->operator_id);
        $this->assertNull($job->agreed_price);
        $this->assertSame(PaymentStatus::Refunded, $p->fresh()->status);
        // Inside the free-cancel window: a strike.
        $this->assertSame(1, $this->owner->fresh()->tractor_strikes);
        Notification::assertSentTo($this->farmer, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_owner_withdrew');
        Notification::assertSentTo($this->operator, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_cancelled');
        Notification::assertSentTo($other, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_job_nearby');

        // Open again: another owner can offer.
        Sanctum::actingAs($other);
        $this->getJson('/api/tractor-jobs/nearby')->assertJsonPath('data.0.id', $job->id);
    }

    public function test_the_farmer_rates_owner_and_operator_apart(): void
    {
        $job = $this->job();
        $this->work($job, 12.5);

        Sanctum::actingAs($this->farmer);
        $targets = $this->getJson("/api/bookings/{$job->id}")->assertJsonPath('data.has_my_review', false)->json('data.review_targets');
        $this->assertSame([[$this->owner->id, 'owner'], [$this->operator->id, 'operator']], array_map(fn ($t) => [$t['id'], $t['role']], $targets));

        $this->postJson("/api/bookings/{$job->id}/review", ['rating' => 5, 'reviewee_id' => $this->owner->id])->assertCreated();
        $this->postJson("/api/bookings/{$job->id}/review", ['rating' => 5, 'reviewee_id' => $this->owner->id])->assertUnprocessable();
        $this->getJson("/api/bookings/{$job->id}")->assertJsonPath('data.has_my_review', false);
        $this->postJson("/api/bookings/{$job->id}/review", ['rating' => 4, 'reviewee_id' => $this->operator->id])->assertCreated()
            ->assertJsonPath('data.direction', 'customer_to_operator');
        $this->getJson("/api/bookings/{$job->id}")->assertJsonPath('data.has_my_review', true);
        $this->assertEquals(4, (float) $this->operator->fresh()->rating_avg);

        // Someone outside the job can't be rated through it.
        $this->postJson("/api/bookings/{$job->id}/review", ['rating' => 1, 'reviewee_id' => $this->farmer->id])->assertUnprocessable();

        // The operator rates the farmer.
        Sanctum::actingAs($this->operator);
        $this->postJson("/api/bookings/{$job->id}/review", ['rating' => 5])->assertCreated()
            ->assertJsonPath('data.direction', 'operator_to_customer');
    }
}
