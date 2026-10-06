<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\SupportThread;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Search, filters, totals and queue navigation on the admin lists. */
class AdminSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Admin->value);
        Sanctum::actingAs($admin);
    }

    public function test_pending_queue_is_oldest_first_and_review_knows_its_neighbours(): void
    {
        $new = Listing::factory()->pending()->create(['submitted_at' => now()->subHour()]);
        $old = Listing::factory()->pending()->create(['submitted_at' => now()->subDays(2)]);
        $mid = Listing::factory()->pending()->create(['submitted_at' => now()->subDay()]);

        $this->getJson('/api/admin/listings')->assertOk()
            ->assertJsonPath('data.0.id', $old->id)
            ->assertJsonPath('data.2.id', $new->id);

        $this->getJson("/api/admin/listings/{$mid->id}")->assertOk()->assertJsonPath('data.queue', [
            'position' => 2, 'total' => 3, 'prev_id' => $old->id, 'next_id' => $new->id,
        ]);
        $approved = Listing::factory()->create();
        $this->getJson("/api/admin/listings/{$approved->id}")->assertOk()->assertJsonMissingPath('data.queue');
    }

    public function test_listings_search_by_title_or_seller(): void
    {
        $seller = User::factory()->create(['name' => 'Rəşad Quliyev']);
        Listing::factory()->pending()->create(['title' => 'John Deere 6155']);
        Listing::factory()->pending()->create(['title' => 'Çiləyici', 'provider_id' => $seller->id]);

        $this->getJson('/api/admin/listings?q=deere')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/listings?q='.urlencode('Rəşad'))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Çiləyici');
    }

    public function test_users_bookings_and_support_search(): void
    {
        $customer = User::factory()->create(['name' => 'Aygün Məmmədova', 'phone' => '+994501112233']);
        User::factory()->create(['name' => 'Başqa']);
        $booking = Booking::factory()->create(['customer_id' => $customer->id]);
        Booking::factory()->create();

        $this->getJson('/api/admin/users?q='.urlencode('Aygün'))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/users?q=1112233')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/bookings?q='.urlencode('Aygün'))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/bookings?q='.$booking->reference)->assertOk()->assertJsonCount(1, 'data');

        $thread = SupportThread::create(['user_id' => $customer->id, 'status' => 'open', 'last_message_at' => now()]);
        $thread->messages()->create(['sender_id' => $customer->id, 'body' => 'Sual']);
        $this->getJson('/api/admin/support?status=awaiting')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/support?status=all&q='.urlencode('Başqa'))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_payment_totals_cover_the_whole_filtered_set_and_link_the_booking(): void
    {
        $booking = Booking::factory()->create();
        Payment::factory()->count(3)->create(['booking_id' => $booking->id, 'amount' => 100, 'status' => PaymentStatus::Held->value]);
        Payment::factory()->create(['amount' => 50, 'status' => PaymentStatus::Refunded->value, 'refunded_amount' => 50]);

        $this->getJson('/api/admin/payments?per_page=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.totals.held.amount', 300)
            ->assertJsonPath('meta.totals.refunded.refunded', 50);

        $this->getJson('/api/admin/payments?q='.$booking->reference)->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.booking.reference', $booking->reference);
    }

    public function test_admin_booking_detail(): void
    {
        $booking = Booking::factory()->create();
        Payment::factory()->create(['booking_id' => $booking->id]);

        $this->getJson("/api/admin/bookings/{$booking->id}")->assertOk()
            ->assertJsonPath('data.reference', $booking->reference)
            ->assertJsonCount(1, 'payments');
    }
}
