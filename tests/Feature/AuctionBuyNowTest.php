<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Auction;
use App\Models\Booking;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\AuctionBoughtNowNotification;
use App\Notifications\AuctionSoldNotification;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Buy Now: the way past a two-month wait. It stands only while the lot is
 * untouched, because once the room has bid the price belongs to the room.
 */
class AuctionBuyNowTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected User $buyer;

    protected User $rival;

    protected Auction $auction;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->seller = $this->member();
        $this->buyer = $this->member();
        $this->rival = $this->member();

        $listing = Listing::factory()->auction()->create([
            'provider_id' => $this->seller->id,
            'lot_grade' => 'reparable',
        ]);
        $this->auction = Auction::factory()->withBuyNow(5000)->create([
            'listing_id' => $listing->id,
            'seller_id' => $this->seller->id,
            'starting_price' => 1000,
        ]);
    }

    protected function member(): User
    {
        $u = User::factory()->create();
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    public function test_the_price_is_public_and_the_offer_is_open(): void
    {
        $this->app['auth']->forgetGuards();

        $this->getJson("/api/auctions/{$this->auction->id}")
            ->assertOk()
            ->assertJsonPath('data.buy_now_price', 5000)
            ->assertJsonPath('data.can_buy_now', true);
    }

    public function test_buying_outright_ends_the_lot_and_creates_the_order(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->buyer);

        $this->postJson("/api/auctions/{$this->auction->id}/buy-now")
            ->assertOk()
            ->assertJsonPath('data.status', 'sold')
            ->assertJsonPath('data.hammer_price', 5000)
            ->assertJsonPath('data.order.status', 'accepted');

        $this->auction->refresh();
        $this->assertSame(AuctionStatus::Sold, $this->auction->status);
        $this->assertSame($this->buyer->id, $this->auction->winner_id);
        $this->assertNotNull($this->auction->bought_now_at);

        $order = Booking::where('auction_id', $this->auction->id)->firstOrFail();
        $this->assertSame(BookingStatus::Accepted, $order->status);
        $this->assertSame(5000.0, (float) $order->agreed_price);
        // The auction's own commission, not the marketplace's.
        $this->assertSame(0.05, $order->commissionRate());

        Notification::assertSentTo($this->buyer, AuctionBoughtNowNotification::class);
        Notification::assertSentTo($this->seller, AuctionSoldNotification::class);
    }

    public function test_the_winner_pays_for_it_through_the_ordinary_escrow(): void
    {
        Sanctum::actingAs($this->buyer);
        $this->postJson("/api/auctions/{$this->auction->id}/buy-now")->assertOk();
        $order = Booking::where('auction_id', $this->auction->id)->firstOrFail();

        $this->postJson("/api/bookings/{$order->id}/payments", ['amount' => 5000, 'method' => 'card'])
            ->assertCreated()
            ->assertJsonPath('data.status', PaymentStatus::Held->value);

        $this->assertDatabaseHas('payments', [
            'booking_id' => $order->id,
            'commission_amount' => 250,   // 5%
            'payout_amount' => 4750,
        ]);
    }

    public function test_the_offer_is_withdrawn_the_moment_somebody_bids(): void
    {
        Sanctum::actingAs($this->rival);
        $this->postJson("/api/auctions/{$this->auction->id}/bids", ['max_amount' => 1200])->assertOk();

        Sanctum::actingAs($this->buyer);
        $this->getJson("/api/auctions/{$this->auction->id}")
            ->assertOk()
            ->assertJsonPath('data.can_buy_now', false);

        $this->postJson("/api/auctions/{$this->auction->id}/buy-now")
            ->assertStatus(422)
            ->assertJsonPath('code', 'buy_now_gone');

        $this->assertSame(AuctionStatus::Live, $this->auction->fresh()->status);
    }

    public function test_a_lot_without_a_buy_now_price_cannot_be_taken_outright(): void
    {
        $this->auction->update(['buy_now_price' => null]);

        Sanctum::actingAs($this->buyer);
        $this->postJson("/api/auctions/{$this->auction->id}/buy-now")
            ->assertStatus(422)
            ->assertJsonPath('code', 'no_buy_now');
    }

    public function test_the_seller_cannot_buy_their_own_lot_and_a_guest_must_sign_in(): void
    {
        Sanctum::actingAs($this->seller);
        $this->postJson("/api/auctions/{$this->auction->id}/buy-now")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->postJson("/api/auctions/{$this->auction->id}/buy-now")->assertUnauthorized();
    }

    public function test_buying_outright_needs_the_same_identity_a_bid_does(): void
    {
        $this->buyer->forceFill(['sima_verified_at' => null])->save();

        Sanctum::actingAs($this->buyer);
        $this->postJson("/api/auctions/{$this->auction->id}/buy-now")->assertForbidden();
    }

    public function test_a_closed_lot_cannot_be_bought(): void
    {
        $this->auction->update(['ends_at' => now()->subMinute()]);

        Sanctum::actingAs($this->buyer);
        $this->postJson("/api/auctions/{$this->auction->id}/buy-now")
            ->assertStatus(422)
            ->assertJsonPath('code', 'auction_ended');
    }
}
