<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\BookingStatus;
use App\Enums\ListingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Auction;
use App\Models\Booking;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\AuctionEndingSoonNotification;
use App\Notifications\AuctionLostNotification;
use App\Notifications\AuctionReserveNotMetNotification;
use App\Notifications\AuctionSoldNotification;
use App\Notifications\AuctionUnpaidNotification;
use App\Notifications\AuctionUnsoldNotification;
use App\Notifications\AuctionWonNotification;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Closing and settlement: the highest bid becomes an accepted order that the
 * existing escrow flow finishes; reserves, deadlines and defaults behave.
 */
class AuctionCloseTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected User $a;

    protected User $b;

    protected Listing $listing;

    protected Auction $auction;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->seller = $this->member();
        $this->a = $this->member();
        $this->b = $this->member();

        $this->listing = Listing::factory()->auction()->create([
            'provider_id' => $this->seller->id,
            'quantity_available' => 5,
            'unit' => 'ton',
        ]);
        $this->auction = Auction::factory()->create([
            'listing_id' => $this->listing->id,
            'seller_id' => $this->seller->id,
            'starting_price' => 500,
        ]);
    }

    protected function member(): User
    {
        $u = User::factory()->create();
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    protected function bid(User $who, int $max): void
    {
        Sanctum::actingAs($who);
        $this->postJson("/api/auctions/{$this->auction->id}/bids", ['max_amount' => $max])->assertOk();
    }

    protected function expire(): void
    {
        $this->auction->update(['ends_at' => now()->subSecond()]);
    }

    public function test_closing_a_won_lot_creates_an_accepted_order_at_the_hammer_price(): void
    {
        Notification::fake();
        $this->bid($this->a, 1000);
        $this->bid($this->b, 1200); // → 1050, b leads
        $this->expire();

        $this->artisan('auctions:close-due')->assertSuccessful();

        $this->auction->refresh();
        $this->assertSame(AuctionStatus::Sold, $this->auction->status);
        $this->assertSame($this->b->id, $this->auction->winner_id);
        $this->assertSame(1050.0, (float) $this->auction->hammer_price);
        $this->assertEqualsWithDelta(now()->addDays(3)->getTimestamp(), $this->auction->payment_due_at->getTimestamp(), 5);

        $order = Booking::where('auction_id', $this->auction->id)->first();
        $this->assertNotNull($order);
        $this->assertSame('order', $order->kind->value);
        $this->assertSame(BookingStatus::Accepted, $order->status);
        $this->assertSame($this->b->id, $order->customer_id);
        $this->assertSame($this->seller->id, $order->provider_id);
        $this->assertSame(1050.0, (float) $order->agreed_price);
        $this->assertSame(5.0, (float) $order->quantity);
        $this->assertSame(210.0, (float) $order->unit_price);
        $this->assertNotNull($order->conversation_id);

        // The order carries the auction commission, not the marketplace one.
        Sanctum::actingAs($this->b);
        $this->getJson("/api/bookings/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.auction_id', $this->auction->id)
            ->assertJsonPath('data.commission_rate', 0.05)
            ->assertJsonPath('data.provider_net', 997.5)
            ->assertJsonPath('data.total_due', 1050);

        Notification::assertSentTo($this->b, AuctionWonNotification::class);
        Notification::assertSentTo($this->seller, AuctionSoldNotification::class);
        Notification::assertSentTo($this->a, AuctionLostNotification::class);
        Notification::assertNotSentTo($this->b, AuctionLostNotification::class);
    }

    public function test_close_is_idempotent_and_leaves_future_lots_alone(): void
    {
        $this->bid($this->a, 1000);

        $this->artisan('auctions:close-due')->assertSuccessful();
        $this->assertSame(AuctionStatus::Live, $this->auction->fresh()->status);

        $this->expire();
        $this->artisan('auctions:close-due')->assertSuccessful();
        $this->artisan('auctions:close-due')->assertSuccessful();

        $this->assertSame(1, Booking::where('auction_id', $this->auction->id)->count());
    }

    public function test_a_lot_with_no_bids_closes_unsold(): void
    {
        Notification::fake();
        $this->expire();

        $this->artisan('auctions:close-due')->assertSuccessful();

        $this->assertSame(AuctionStatus::Unsold, $this->auction->fresh()->status);
        $this->assertDatabaseMissing('bookings', ['auction_id' => $this->auction->id]);
        Notification::assertSentTo($this->seller, AuctionUnsoldNotification::class);
    }

    public function test_reserve_not_met_opens_a_decision_window_the_seller_can_accept(): void
    {
        Notification::fake();
        $this->auction->update(['reserve_price' => 2000]);
        $this->bid($this->a, 1000);
        $this->expire();

        $this->artisan('auctions:close-due')->assertSuccessful();

        $this->auction->refresh();
        $this->assertSame(AuctionStatus::ReserveNotMet, $this->auction->status);
        $this->assertEqualsWithDelta(now()->addHours(48)->getTimestamp(), $this->auction->reserve_decision_due_at->getTimestamp(), 5);
        Notification::assertSentTo($this->seller, AuctionReserveNotMetNotification::class);
        Notification::assertSentTo($this->a, AuctionReserveNotMetNotification::class);

        // Nobody but the seller may decide.
        Sanctum::actingAs($this->a);
        $this->patchJson("/api/auctions/{$this->auction->id}/accept-reserve")->assertForbidden();

        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/auctions/{$this->auction->id}/accept-reserve")
            ->assertOk()
            ->assertJsonPath('data.status', 'sold')
            ->assertJsonPath('data.hammer_price', 500)
            ->assertJsonPath('data.order.status', 'accepted');

        Notification::assertSentTo($this->a, AuctionWonNotification::class);
    }

    public function test_seller_can_decline_the_top_bid(): void
    {
        Notification::fake();
        $this->auction->update(['reserve_price' => 2000]);
        $this->bid($this->a, 1000);
        $this->expire();
        $this->artisan('auctions:close-due');

        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/auctions/{$this->auction->id}/decline-reserve")
            ->assertOk()
            ->assertJsonPath('data.status', 'unsold');

        Notification::assertSentTo($this->a, AuctionUnsoldNotification::class);
    }

    public function test_a_lapsed_reserve_decision_sweeps_to_unsold(): void
    {
        $this->auction->update(['reserve_price' => 2000]);
        $this->bid($this->a, 1000);
        $this->expire();
        $this->artisan('auctions:close-due');

        $this->travelTo(now()->addHours(49));
        $this->artisan('auctions:sweep')->assertSuccessful();

        $this->assertSame(AuctionStatus::Unsold, $this->auction->fresh()->status);

        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/auctions/{$this->auction->id}/accept-reserve")->assertForbidden();
    }

    public function test_winner_pays_escrow_and_completion_draws_down_the_whole_lot(): void
    {
        $this->bid($this->a, 1000);
        $this->expire();
        $this->artisan('auctions:close-due');
        $order = Booking::where('auction_id', $this->auction->id)->firstOrFail();

        // Winner funds escrow with exactly the hammer price.
        Sanctum::actingAs($this->a);
        $this->postJson("/api/bookings/{$order->id}/payments", ['amount' => 999, 'method' => 'card'])->assertStatus(422);
        $this->postJson("/api/bookings/{$order->id}/payments", ['amount' => 500, 'method' => 'card'])
            ->assertCreated()
            ->assertJsonPath('data.status', PaymentStatus::Held->value);

        // Handover: seller marks done, winner confirms → released at 95%.
        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/bookings/{$order->id}/complete")->assertOk();
        Sanctum::actingAs($this->a);
        $this->patchJson("/api/bookings/{$order->id}/confirm-done")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Completed->value);

        $this->assertDatabaseHas('payments', [
            'booking_id' => $order->id,
            'status' => PaymentStatus::Completed->value,
            'payout_amount' => 475,
            'commission_amount' => 25,
        ]);

        $this->listing->refresh();
        $this->assertSame(0.0, (float) $this->listing->quantity_available);
        $this->assertSame(ListingStatus::OutOfStock, $this->listing->status);
    }

    public function test_neither_side_can_back_out_of_an_auction_order(): void
    {
        $this->bid($this->a, 1000);
        $this->expire();
        $this->artisan('auctions:close-due');
        $order = Booking::where('auction_id', $this->auction->id)->firstOrFail();

        Sanctum::actingAs($this->a);
        $this->patchJson("/api/bookings/{$order->id}/cancel")->assertForbidden();

        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/bookings/{$order->id}/withdraw")->assertForbidden();
    }

    public function test_an_unpaid_order_lapses_with_a_strike_and_the_lot_can_be_relisted(): void
    {
        Notification::fake();
        $this->bid($this->a, 1000);
        $this->expire();
        $this->artisan('auctions:close-due');
        $order = Booking::where('auction_id', $this->auction->id)->firstOrFail();

        // Relisting is not possible while the order is open.
        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/auctions/{$this->auction->id}/relist")->assertForbidden();

        $this->travelTo(now()->addDays(4));
        $this->artisan('auctions:sweep')->assertSuccessful();

        $this->assertSame(AuctionStatus::Unpaid, $this->auction->fresh()->status);
        $this->assertSame(BookingStatus::Cancelled, $order->fresh()->status);
        $this->assertSame('auction_unpaid', $order->fresh()->cancellation_reason);
        $this->assertSame(1, $this->a->fresh()->auction_strikes);
        Notification::assertSentTo($this->a, AuctionUnpaidNotification::class);
        Notification::assertSentTo($this->seller, AuctionUnpaidNotification::class);

        $relist = $this->patchJson("/api/auctions/{$this->auction->id}/relist", ['starting_price' => 400, 'duration_days' => 3])
            ->assertCreated()
            ->assertJsonPath('data.status', 'live')
            ->assertJsonPath('data.starting_price', 400)
            ->assertJsonPath('data.duration_days', 3)
            ->assertJsonPath('data.bid_count', 0);
        $this->assertNotSame($this->auction->id, $relist->json('data.id'));
        $this->assertSame(2, Auction::where('listing_id', $this->listing->id)->count());
    }

    public function test_watchers_and_trailing_bidders_hear_that_a_lot_is_ending_soon(): void
    {
        Notification::fake();
        $watcher = $this->member();
        Sanctum::actingAs($watcher);
        $this->postJson("/api/auctions/{$this->auction->id}/watch")->assertOk()->assertJsonPath('data.is_watching', true);

        $this->bid($this->a, 1000);
        $this->bid($this->b, 800); // a leads, b trails
        $this->auction->update(['ends_at' => now()->addMinutes(30)]);

        $this->artisan('auctions:close-due')->assertSuccessful();

        Notification::assertSentTo($watcher, AuctionEndingSoonNotification::class);
        Notification::assertSentTo($this->b, AuctionEndingSoonNotification::class);
        Notification::assertNotSentTo($this->a, AuctionEndingSoonNotification::class);
        Notification::assertNotSentTo($this->seller, AuctionEndingSoonNotification::class);

        // Only once.
        $this->artisan('auctions:close-due')->assertSuccessful();
        Notification::assertSentToTimes($watcher, AuctionEndingSoonNotification::class, 1);
    }
}
