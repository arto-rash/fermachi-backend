<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\OperatorInvite;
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
 * The hourly tractor-jobs:sweep (FLOWS.md "Traktor işi" → Sweeper): each
 * reminder once, lapsed invites and windows closed, unpaid and operator-less
 * jobs cancelled in time.
 */
class TractorSweepTest extends TestCase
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

    private function postJob(int $startInDays, int $windowDays = 10): Booking
    {
        Sanctum::actingAs($this->farmer);

        return Booking::findOrFail($this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => Farm::where('user_id', $this->farmer->id)->value('id'),
            'window_start' => now('Asia/Baku')->addDays($startInDays)->toDateString(),
            'window_end' => now('Asia/Baku')->addDays($startInDays + $windowDays)->toDateString(),
            'price_min_per_ha' => 55, 'price_max_per_ha' => 70,
        ])->assertCreated()->json('data.id'));
    }

    private function won(int $startInDays): Booking
    {
        $job = $this->postJob($startInDays);
        Sanctum::actingAs($this->owner);
        $offer = $this->postJson("/api/tractor-jobs/{$job->id}/offers", [
            'equipment_id' => $this->tractor->id, 'price_per_ha' => 64,
            'start_date' => $job->window_start->toDateString(), 'end_date' => $job->window_start->toDateString(),
        ])->assertCreated()->json('data.id');
        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/job-offers/{$offer}/accept")->assertOk();

        return $job->fresh();
    }

    private function hire(Booking $job): int
    {
        Sanctum::actingAs($this->owner);
        $invite = $this->postJson("/api/tractor-jobs/{$job->id}/invites", ['operator_id' => $this->operator->id, 'rate_per_ha' => 8])->assertCreated()->json('data.id');
        Sanctum::actingAs($this->operator);
        $this->patchJson("/api/operator-invites/{$invite}/accept")->assertOk();

        return $invite;
    }

    private function sweep(): void
    {
        $this->artisan('tractor-jobs:sweep')->assertSuccessful();
    }

    private function sentCount(User $u, string $type): int
    {
        return Notification::sent($u, TractorJobNotification::class, fn ($n) => $n->type === $type)->count();
    }

    public function test_a_job_with_no_offers_gets_one_nudge_then_expires_after_its_window(): void
    {
        $job = $this->postJob(startInDays: 2, windowDays: 3);
        $this->sweep();
        $this->sweep();
        $this->assertSame(1, $this->sentCount($this->farmer, 'tractor_no_offers'));

        // The old pending-expiry sweep leaves it alone past its window start…
        $this->travel(3)->days();
        $this->artisan('bookings:expire-pending');
        $this->assertSame(BookingStatus::Pending, $job->fresh()->status);

        // …and this one closes it once the window is over.
        $this->travel(4)->days();
        $this->sweep();
        $this->assertSame(BookingStatus::Cancelled, $job->fresh()->status);
        $this->assertSame('expired', $job->fresh()->cancellation_reason);
        $this->assertSame(1, $this->sentCount($this->farmer, 'tractor_job_expired'));
    }

    public function test_an_unanswered_invite_lapses_and_the_owner_is_told(): void
    {
        $job = $this->won(startInDays: 30);
        Sanctum::actingAs($this->owner);
        $id = $this->postJson("/api/tractor-jobs/{$job->id}/invites", ['operator_id' => $this->operator->id, 'rate_per_ha' => 8])->json('data.id');

        $this->travel(49)->hours();
        $this->sweep();
        $this->assertSame(OperatorInvite::EXPIRED, OperatorInvite::find($id)->status);
        $this->assertSame(1, $this->sentCount($this->owner, 'tractor_invite_expired'));
    }

    public function test_no_operator_means_reminders_then_a_cancel_with_refund(): void
    {
        $job = $this->won(startInDays: 10);
        $this->hire($job);
        Sanctum::actingAs($this->farmer);
        $this->postJson("/api/bookings/{$job->id}/payments", ['amount' => 800, 'method' => 'card'])->assertCreated();
        // The operator leaves after it was paid.
        Sanctum::actingAs($this->operator);
        $this->patchJson("/api/tractor-jobs/{$job->id}/operator/withdraw")->assertOk();

        $starts = Carbon::parse($job->start_date->toDateString(), 'Asia/Baku');
        $this->travelTo($starts->copy()->subDays(5)->addHour());
        $this->sweep();
        $this->travelTo($starts->copy()->subDays(2)->addHour());
        $this->sweep();
        $this->sweep();
        $this->assertSame(2, $this->sentCount($this->owner, 'tractor_needs_operator'));

        $this->travelTo($starts->copy()->addHour());
        $this->sweep();
        $job->refresh();
        $this->assertSame(BookingStatus::Cancelled, $job->status);
        $this->assertSame('no_operator', $job->cancellation_reason);
        $this->assertSame(PaymentStatus::Refunded, Payment::where('booking_id', $job->id)->first()->status);
        $this->assertSame(1, $this->sentCount($this->farmer, 'tractor_no_operator_cancelled'));
    }

    public function test_an_unpaid_job_is_reminded_then_cancelled_the_day_before(): void
    {
        $job = $this->won(startInDays: 10);
        $this->hire($job);
        $due = $job->fresh()->funding_due_at;

        $this->travelTo($due->copy()->subDays(2)->addMinute());
        $this->sweep();
        $this->travelTo($due->copy()->addMinute());
        $this->sweep();
        $this->assertSame(2, $this->sentCount($this->farmer, 'tractor_funding_due'));

        $this->travelTo(Carbon::parse($job->start_date->toDateString(), 'Asia/Baku')->subHours(20));
        $this->sweep();
        $this->assertSame('unfunded', $job->fresh()->cancellation_reason);
        foreach ([$this->farmer, $this->owner, $this->operator] as $u) {
            $this->assertSame(1, $this->sentCount($u, 'tractor_unfunded_cancelled'));
        }
    }

    public function test_everyone_hears_the_day_before_a_paid_job(): void
    {
        $job = $this->won(startInDays: 10);
        $this->hire($job);
        Sanctum::actingAs($this->farmer);
        $this->postJson("/api/bookings/{$job->id}/payments", ['amount' => 800, 'method' => 'card'])->assertCreated();

        $this->travelTo(Carbon::parse($job->start_date->toDateString(), 'Asia/Baku')->subHours(10));
        $this->sweep();
        $this->sweep();
        foreach ([$this->farmer, $this->owner, $this->operator] as $u) {
            $this->assertSame(1, $this->sentCount($u, 'tractor_starts_tomorrow'));
        }
        $this->assertSame(BookingStatus::Scheduled, $job->fresh()->status);
    }
}
