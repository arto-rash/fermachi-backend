<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Auction;
use App\Models\AuctionEvent;
use App\Models\Booking;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\SupportThread;
use App\Models\User;
use App\Support\AdminInbox;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The admin work inbox: what gets flagged, and the endpoints that report it. */
class AdminInboxTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
    }

    private function reason(Booking $b): ?string
    {
        return AdminInbox::bookingReasons([$b->id])[$b->id] ?? null;
    }

    private function booking(array $attrs = [], ?string $payment = null, array $paymentAttrs = []): Booking
    {
        $b = Booking::factory()->create($attrs + ['status' => BookingStatus::Accepted->value]);
        if ($payment !== null) {
            Payment::factory()->create(['booking_id' => $b->id, 'payer_id' => $b->customer_id, 'status' => $payment] + $paymentAttrs);
        }

        return $b;
    }

    public function test_paid_job_not_started_a_day_after_its_start_is_flagged(): void
    {
        $late = $this->booking(['scheduled_for' => now()->subHours(25)], PaymentStatus::Held->value);
        $recent = $this->booking(['scheduled_for' => now()->subHours(23)], PaymentStatus::Held->value);

        $this->assertSame('overdue_start', $this->reason($late));
        $this->assertNull($this->reason($recent));
    }

    public function test_agreed_but_unpaid_after_the_start_is_flagged_except_auction_orders(): void
    {
        $unpaid = $this->booking(['scheduled_for' => now()->subHour(), 'agreed_price' => 100]);
        $noPrice = $this->booking(['scheduled_for' => now()->subHour()]);
        $future = $this->booking(['scheduled_for' => now()->addHour(), 'agreed_price' => 100]);

        $this->assertSame('unfunded_past_start', $this->reason($unpaid));
        $this->assertNull($this->reason($noPrice));
        $this->assertNull($this->reason($future));
    }

    public function test_buyer_not_confirming_for_three_days_is_flagged(): void
    {
        $stuck = $this->booking([
            'status' => BookingStatus::InProgress->value,
            'scheduled_for' => now()->subDays(5),
            'started_at' => now()->subDays(5),
            'provider_done_at' => now()->subHours(73),
        ], PaymentStatus::Held->value, ['processed_at' => now()->subDays(1)]);
        $fresh = $this->booking([
            'status' => BookingStatus::InProgress->value,
            'scheduled_for' => now()->subDays(5),
            'started_at' => now()->subDays(5),
            'provider_done_at' => now()->subHours(71),
        ], PaymentStatus::Held->value, ['processed_at' => now()->subDays(1)]);

        $this->assertSame('awaiting_confirmation', $this->reason($stuck));
        $this->assertNull($this->reason($fresh));
    }

    public function test_funded_a_week_ago_and_not_done_is_stale(): void
    {
        $stale = $this->booking([
            'status' => BookingStatus::InProgress->value,
            'scheduled_for' => now()->subDays(9),
            'started_at' => now()->subDays(9),
        ], PaymentStatus::Held->value, ['processed_at' => now()->subDays(8)]);
        $fine = $this->booking([
            'status' => BookingStatus::InProgress->value,
            'scheduled_for' => now()->subDays(2),
            'started_at' => now()->subDays(2),
        ], PaymentStatus::Held->value, ['processed_at' => now()->subDays(6)]);

        $this->assertSame('stale', $this->reason($stale));
        $this->assertNull($this->reason($fine));
    }

    public function test_recent_failed_payment_on_an_unfunded_order_is_flagged(): void
    {
        $failed = $this->booking([], PaymentStatus::Failed->value);
        $recovered = $this->booking([], PaymentStatus::Failed->value);
        Payment::factory()->create(['booking_id' => $recovered->id, 'payer_id' => $recovered->customer_id, 'status' => PaymentStatus::Held->value]);
        $old = $this->booking([], PaymentStatus::Failed->value, ['created_at' => now()->subDays(8)]);

        $this->assertSame('payment_failed', $this->reason($failed));
        $this->assertNull($this->reason($recovered));
        $this->assertNull($this->reason($old));
    }

    public function test_finished_bookings_are_never_flagged(): void
    {
        $done = $this->booking([
            'status' => BookingStatus::Completed->value,
            'scheduled_for' => now()->subDays(10),
            'agreed_price' => 100,
        ], PaymentStatus::Failed->value);

        $this->assertNull($this->reason($done));
    }

    public function test_support_awaits_a_reply_only_when_the_member_spoke_last(): void
    {
        $member = User::factory()->create();
        $waiting = SupportThread::create(['user_id' => $member->id, 'status' => 'open', 'last_message_at' => now()]);
        $waiting->messages()->create(['sender_id' => $member->id, 'body' => 'Kömək edin']);

        $other = User::factory()->create();
        $answered = SupportThread::create(['user_id' => $other->id, 'status' => 'open', 'last_message_at' => now()]);
        $answered->messages()->create(['sender_id' => $other->id, 'body' => 'Salam', 'created_at' => now()->subMinute()]);
        $answered->messages()->create(['sender_id' => $this->admin->id, 'body' => 'Buyurun']);

        $this->assertSame([$waiting->id], AdminInbox::awaitingSupport()->pluck('id')->all());
    }

    public function test_auction_reasons(): void
    {
        $draft = Auction::factory()->draft()->create();
        $draft->listing->update(['approval_status' => 'approved']);

        $due = Auction::factory()->create([
            'status' => AuctionStatus::Sold->value,
            'ends_at' => now()->subDays(2),
            'payment_due_at' => now()->addHours(10),
        ]);
        $later = Auction::factory()->create([
            'status' => AuctionStatus::Sold->value,
            'ends_at' => now()->subDays(1),
            'payment_due_at' => now()->addDays(2),
        ]);

        $reasons = AdminInbox::auctionReasons([$draft->id, $due->id, $later->id]);
        $this->assertSame('stuck_draft', $reasons[$draft->id] ?? null);
        $this->assertSame('payment_overdue_soon', $reasons[$due->id] ?? null);
        $this->assertArrayNotHasKey($later->id, $reasons);
    }

    public function test_counts_and_inbox_endpoints(): void
    {
        Listing::factory()->pending()->count(2)->create();
        $this->booking(['scheduled_for' => now()->subHours(30)], PaymentStatus::Held->value);
        AuctionEvent::factory()->create(['status' => 'draft', 'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(3)]);

        Sanctum::actingAs($this->admin);

        $this->getJson('/api/admin/inbox/counts')->assertOk()->assertJson(['data' => [
            'listings_pending' => 2,
            'support_awaiting' => 0,
            'bookings_attention' => 1,
            // HƏRRAC (disabled): the draft sale counted 1 (total 4) while auctions ran.
            'auctions_attention' => 0,
            'total' => 3,
        ]]);

        $this->getJson('/api/admin/inbox')->assertOk()
            ->assertJsonCount(2, 'data.listings')
            ->assertJsonPath('data.bookings.0.attention_reason', 'overdue_start')
            // HƏRRAC (disabled): was 1.
            ->assertJsonCount(0, 'data.sales');

        $this->getJson('/api/admin/bookings?attention=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attention_reason', 'overdue_start');
    }

    public function test_members_cannot_see_the_inbox(): void
    {
        $member = User::factory()->create();
        $member->assignRole(UserRole::Member->value);
        Sanctum::actingAs($member);

        $this->getJson('/api/admin/inbox/counts')->assertForbidden();
        $this->getJson('/api/admin/activity')->assertForbidden();
    }
}
