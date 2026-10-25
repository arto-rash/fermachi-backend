<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\AdminActionLog;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\TractorService;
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
 * How a farmer pays a tractor job (FLOWS.md "Traktor işi" → Money): cash
 * (no prepay, ready at once, the owner owes our commission) or a bank
 * transfer to us (an admin marks it received). A card is "coming soon", and
 * an admin can move a job to any stage with a note.
 *
 * The job: 12.5 ha of şum at 64 ₼/ha = 800 ₼.
 */
class TractorPaymentMethodsTest extends TestCase
{
    use RefreshDatabase;

    protected User $farmer;

    protected User $owner;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        config(['marketplace.tractor.enabled' => true]);
        Notification::fake();

        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
        $this->farmer = $this->member();
        Farm::factory()->create(['user_id' => $this->farmer->id, 'latitude' => 40.6828, 'longitude' => 46.3606, 'size_hectares' => 12.5]);
        $this->owner = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved']);
        $tractor = Equipment::factory()->create([
            'user_id' => $this->owner->id, 'category_id' => Category::where('slug', 'tractor')->value('id'),
            'base_lat' => 40.70, 'base_lng' => 46.40, 'service_radius_km' => 50,
        ]);
        $sum = Category::where('slug', 'primary-ploughing')->value('id');
        $tractor->functions()->attach($sum, ['price_per_ha' => 64]);
        TractorService::where('category_id', $sum)->update(['reference_price_per_ha' => 64]);
    }

    private function member(array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['phone_verified_at' => now()]);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    private function job(int $startInDays = 30): Booking
    {
        Sanctum::actingAs($this->farmer);
        $id = $this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => Farm::where('user_id', $this->farmer->id)->value('id'),
            'window_start' => now('Asia/Baku')->addDays($startInDays)->toDateString(),
            'window_end' => now('Asia/Baku')->addDays($startInDays + 10)->toDateString(),
        ])->assertCreated()->json('data.id');
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/tractor-jobs/{$id}/take")->assertOk();

        return Booking::findOrFail($id);
    }

    private function pay(Booking $job, string $method, int $amount = 800)
    {
        Sanctum::actingAs($this->farmer);

        return $this->postJson("/api/bookings/{$job->id}/payments", ['amount' => $amount, 'method' => $method]);
    }

    /** Reach the first work day, start, mark done with $actual ha, confirm. */
    private function work(Booking $job, float $actual): void
    {
        $this->travelTo(Carbon::parse($job->start_date->toDateString().' 09:00', 'Asia/Baku'));
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/bookings/{$job->id}/start")->assertOk();
        $this->patchJson("/api/bookings/{$job->id}/complete", ['actual_hectares' => $actual])->assertOk();
        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/bookings/{$job->id}/confirm-done")->assertOk();
    }

    public function test_a_card_is_coming_soon(): void
    {
        $job = $this->job();
        foreach (['card', 'mobile_money'] as $method) {
            $this->pay($job, $method)->assertUnprocessable()->assertJsonPath('message', __('messages.card_soon'));
        }
        $this->assertSame(0, Payment::count());
    }

    public function test_cash_makes_the_job_ready_and_the_owner_owes_the_commission(): void
    {
        $job = $this->job();
        $this->pay($job, 'cash')->assertCreated()
            ->assertJsonPath('data.method', 'cash')
            ->assertJsonPath('data.provider', 'cash')
            ->assertJsonPath('data.commission_owed', true)
            ->assertJsonPath('data.commission_amount', 80);
        $this->getJson("/api/bookings/{$job->id}")
            ->assertJsonPath('data.stage', 'ready')
            ->assertJsonPath('data.payment_method', 'cash')
            ->assertJsonPath('data.is_funded', true);
        Notification::assertSentTo($this->owner, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_funded');
        // Paid already: no second payment.
        $this->pay($job, 'cash')->assertForbidden();

        // 10 of 12.5 ha worked: the farmer hands over 640, we're owed 64.
        $this->work($job, 10);
        $this->assertSame('completed', $job->fresh()->status->value);
        $p = Payment::sole();
        $this->assertSame(PaymentStatus::Completed, $p->status);
        $this->assertTrue($p->commission_owed);
        $this->assertEquals(64, (float) $p->commission_amount);
        $this->assertEquals(576, (float) $p->payout_amount);
        Notification::assertSentTo($this->farmer, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_completed_cash');
        Notification::assertSentTo($this->owner, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_cash_due' && $n->params['commission'] === '64');
        Notification::assertNotSentTo($this->owner, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_paid');
    }

    public function test_a_bank_transfer_waits_for_the_admin_and_the_sweep_leaves_it(): void
    {
        Setting::putValue('contact', ['bank_name' => 'Kapital Bank', 'bank_iban' => 'AZ21NABZ00000000137010001944']);
        $job = $this->job(startInDays: 2);
        $id = $this->pay($job, 'bank_transfer')->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.provider', 'bank')
            ->assertJsonPath('data.bank_details.bank_name', 'Kapital Bank')
            ->json('data.id');
        $this->getJson("/api/bookings/{$job->id}")
            ->assertJsonPath('data.stage', 'awaiting_bank')
            ->assertJsonPath('data.payment_method', 'bank_transfer')
            ->assertJsonPath('data.is_funded', false);
        // Declared once.
        $this->pay($job, 'cash')->assertUnprocessable();

        // Past the payment deadline the sweep would cancel an unpaid job; a
        // declared transfer is left for the admin.
        $this->travelTo($job->workStartsAt()->subHours(2));
        $this->artisan('tractor-jobs:sweep')->assertSuccessful();
        $this->assertSame('accepted', $job->fresh()->status->value);

        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/admin/payments/{$id}/received")->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/payments?status=pending&method=bank_transfer')->assertJsonPath('data.0.id', $id);
        $this->getJson("/api/admin/bookings/{$job->id}")->assertJsonPath('data.attention_reason', 'bank_transfer_pending');
        $this->patchJson("/api/admin/payments/{$id}/received")->assertOk()
            ->assertJsonPath('data.status', 'held')
            ->assertJsonPath('data.commission_owed', false)
            ->assertJsonPath('data.commission_amount', 80);
        $this->patchJson("/api/admin/payments/{$id}/received")->assertUnprocessable();
        $this->assertSame('scheduled', $job->fresh()->status->value);
        $this->assertSame('payment.received', AdminActionLog::sole()->action->value);
        Notification::assertSentTo($this->owner, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_funded');
    }

    public function test_bank_details_are_admin_settings_shown_to_everyone(): void
    {
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/admin/settings/contact', [
            'phone' => '+994 99 805 55 10', 'socials' => [],
            'bank_name' => 'Kapital Bank', 'bank_iban' => 'az21 nabz 0000 0000 1370 1000 1944', 'bank_recipient' => 'Fermachi MMC', 'bank_voen' => '1234567890',
        ])->assertOk()->assertJsonPath('data.bank_iban', 'AZ21NABZ00000000137010001944');
        // Left out: kept.
        $this->putJson('/api/admin/settings/contact', ['phone' => '+994 99 805 55 11', 'socials' => []])->assertOk()
            ->assertJsonPath('data.bank_recipient', 'Fermachi MMC');
        $this->getJson('/api/settings/contact')->assertJsonPath('data.bank_voen', '1234567890');
    }

    public function test_cancelling_voids_a_declared_transfer(): void
    {
        $job = $this->job();
        $id = $this->pay($job, 'bank_transfer')->assertCreated()->json('data.id');
        $this->patchJson("/api/bookings/{$job->id}/cancel")->assertOk();
        $p = Payment::find($id);
        $this->assertSame(PaymentStatus::Failed, $p->status);
        $this->assertSame('cancelled', $p->metadata['voided']);
    }

    // ---- Admin status moves --------------------------------------------------

    private function move(Booking $job, string $to, int $status = 200)
    {
        Sanctum::actingAs($this->admin);

        return $this->patchJson("/api/admin/bookings/{$job->id}/status", ['status' => $to, 'note' => 'Zəng etdik'])->assertStatus($status);
    }

    public function test_admin_moves_need_a_note_and_a_tractor_job(): void
    {
        $job = $this->job();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/bookings/{$job->id}/status", ['status' => 'ready'])->assertUnprocessable();
        $this->patchJson("/api/admin/bookings/{$job->id}/status", ['status' => 'paid', 'note' => 'x'])->assertUnprocessable();
        $other = Booking::factory()->create();
        $this->patchJson("/api/admin/bookings/{$other->id}/status", ['status' => 'ready', 'note' => 'x'])->assertUnprocessable();
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/bookings/{$job->id}/status", ['status' => 'ready', 'note' => 'x'])->assertForbidden();
    }

    public function test_admin_marks_a_job_ready_receiving_a_declared_transfer(): void
    {
        $job = $this->job();
        $id = $this->pay($job, 'bank_transfer')->json('data.id');
        $this->move($job, 'ready')->assertJsonPath('data.stage', 'ready');
        $this->move($job, 'ready', 422);
        $this->assertSame(PaymentStatus::Held, Payment::find($id)->status);

        $log = AdminActionLog::where('action', 'booking.status_changed')->sole();
        $this->assertSame('booking', $log->subject_type);
        $this->assertSame(['awaiting_bank', 'ready', 'Zəng etdik'], [$log->meta['from'], $log->meta['to'], $log->meta['note']]);
        foreach ([$this->farmer, $this->owner] as $u) {
            Notification::assertSentTo($u, TractorJobNotification::class, fn ($n, $ch, $to) => $n->type === 'admin_status_changed'
                && $n->toArray($to)['note'] === 'Zəng etdik' && str_contains($n->toArray($to)['body'], 'Zəng etdik'));
        }
    }

    public function test_admin_completes_a_job_settling_the_escrow(): void
    {
        $job = $this->job();
        $id = $this->pay($job, 'bank_transfer')->json('data.id');
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/payments/{$id}/received")->assertOk();
        $this->move($job, 'in_progress')->assertJsonPath('data.stage', 'in_progress');
        $this->assertNotNull($job->fresh()->started_at);
        $this->move($job, 'completed')->assertJsonPath('data.stage', 'completed');

        $job->refresh();
        $this->assertEquals(800, (float) $job->final_price);
        $this->assertNotNull($job->completed_at);
        $p = Payment::find($id);
        $this->assertSame(PaymentStatus::Completed, $p->status);
        $this->assertEquals(720, (float) $p->payout_amount);
    }

    public function test_admin_cancels_a_job_refunding_the_escrow(): void
    {
        $job = $this->job();
        $id = $this->pay($job, 'bank_transfer')->json('data.id');
        $this->move($job, 'ready');
        $this->move($job, 'cancelled')->assertJsonPath('data.stage', 'cancelled');
        $p = Payment::find($id);
        $this->assertSame(PaymentStatus::Refunded, $p->status);
        $this->assertEquals(800, (float) $p->refunded_amount);
        $this->assertSame('admin', $job->fresh()->cancellation_reason);
    }

    public function test_admin_reopens_a_job_for_the_nearby_feed(): void
    {
        $job = $this->job();
        $this->pay($job, 'cash')->assertCreated();
        $this->move($job, 'open')->assertJsonPath('data.stage', 'open')->assertJsonPath('data.provider', null);

        $job->refresh();
        $this->assertNull($job->provider_id);
        $this->assertNull($job->operator_id);
        $this->assertNull($job->funding_due_at);
        $this->assertSame(PaymentStatus::Refunded, Payment::sole()->status);
        Notification::assertSentTo($this->owner, TractorJobNotification::class, fn ($n) => $n->type === 'admin_status_changed');

        // Back in the feed, and an open job can't be "ready" without a taker.
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/tractor-jobs/nearby')->assertJsonPath('data.0.id', $job->id)->assertJsonPath('data.0.can_take', true);
        $this->move($job, 'ready', 422);
        $this->move($job, 'open', 422);
    }
}
