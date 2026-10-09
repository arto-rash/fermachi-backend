<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\UserRole;
use App\Models\Auction;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\AuctionCancelledNotification;
use App\Services\Auction\AuctionEngine;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Who sees what, watching, the member's own lists, and cancelling. */
class AuctionAccessTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected User $bidder;

    protected User $other;

    protected Auction $auction;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->seller = $this->member();
        $this->bidder = $this->member();
        $this->other = $this->member();

        $listing = Listing::factory()->auction()->create(['provider_id' => $this->seller->id]);
        $this->auction = Auction::factory()->create([
            'listing_id' => $listing->id,
            'seller_id' => $this->seller->id,
            'starting_price' => 200,
        ]);
    }

    protected function member(): User
    {
        $u = User::factory()->create();
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    /** Forget the acting user so the next request is anonymous. */
    protected function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    public function test_a_guest_can_browse_lots_and_history_without_viewer_fields(): void
    {
        app(AuctionEngine::class)->placeBid($this->auction, $this->bidder, 300);

        $list = $this->getJson('/api/auctions')->assertOk();
        $this->assertSame($this->auction->id, $list->json('data.0.id'));
        $this->assertNotEmpty($list->json('data.0.listing.title'));
        $this->assertArrayNotHasKey('am_leading', $list->json('data.0'));

        $show = $this->getJson("/api/auctions/{$this->auction->id}")->assertOk();
        $this->assertEquals(200, $show->json('data.current_price'));
        $this->assertSame(1, $show->json('data.leading_alias_no'));
        $this->assertArrayNotHasKey('my_max_bid', $show->json('data'));
        $this->assertNotNull($show->json('data.server_time'));
        $this->assertGreaterThan(0, $show->json('data.seconds_left'));

        $this->getJson("/api/auctions/{$this->auction->id}/bids")->assertOk()->assertJsonCount(1, 'data');

        // Guests cannot bid or watch.
        $this->postJson("/api/auctions/{$this->auction->id}/bids", ['max_amount' => 400])->assertUnauthorized();
        $this->postJson("/api/auctions/{$this->auction->id}/watch")->assertUnauthorized();
    }

    public function test_viewer_fields_describe_the_requesting_member_only(): void
    {
        Sanctum::actingAs($this->bidder);
        $this->postJson("/api/auctions/{$this->auction->id}/bids", ['max_amount' => 300])->assertOk();
        $this->getJson("/api/auctions/{$this->auction->id}")
            ->assertOk()
            ->assertJsonPath('data.am_leading', true)
            ->assertJsonPath('data.my_max_bid', 300)
            ->assertJsonPath('data.my_alias_no', 1)
            ->assertJsonPath('data.can_bid', true)
            ->assertJsonPath('data.is_seller', false);

        Sanctum::actingAs($this->other);
        $this->getJson("/api/auctions/{$this->auction->id}")
            ->assertOk()
            ->assertJsonPath('data.am_leading', false)
            ->assertJsonPath('data.my_max_bid', null)
            ->assertJsonPath('data.my_alias_no', null);

        Sanctum::actingAs($this->seller);
        $this->getJson("/api/auctions/{$this->auction->id}")
            ->assertOk()
            ->assertJsonPath('data.is_seller', true)
            ->assertJsonPath('data.can_bid', false)
            ->assertJsonPath('data.can_cancel', false); // has a bid
    }

    public function test_watch_and_unwatch(): void
    {
        Sanctum::actingAs($this->other);
        $this->postJson("/api/auctions/{$this->auction->id}/watch")->assertOk()->assertJsonPath('data.is_watching', true);
        $this->postJson("/api/auctions/{$this->auction->id}/watch")->assertOk(); // idempotent
        $this->assertDatabaseCount('auction_watchers', 1);

        $this->getJson('/api/me/auctions?role=watching')->assertOk()->assertJsonCount(1, 'data');

        $this->deleteJson("/api/auctions/{$this->auction->id}/watch")->assertOk()->assertJsonPath('data.is_watching', false);
        $this->assertDatabaseCount('auction_watchers', 0);

        // The seller cannot watch their own lot.
        Sanctum::actingAs($this->seller);
        $this->postJson("/api/auctions/{$this->auction->id}/watch")->assertForbidden();
    }

    public function test_my_auctions_filters_by_role(): void
    {
        Sanctum::actingAs($this->bidder);
        $this->postJson("/api/auctions/{$this->auction->id}/bids", ['max_amount' => 300])->assertOk();

        $this->getJson('/api/me/auctions?role=bidding')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.am_leading', true);
        $this->getJson('/api/me/auctions?role=selling')->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($this->seller);
        $this->getJson('/api/me/auctions')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.is_seller', true);
        $this->getJson('/api/me/auctions?role=bidding')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_seller_can_cancel_only_before_the_first_bid(): void
    {
        Sanctum::actingAs($this->other);
        $this->patchJson("/api/auctions/{$this->auction->id}/cancel")->assertForbidden();

        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/auctions/{$this->auction->id}/cancel", ['reason' => 'Satıldı'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(AuctionStatus::Cancelled, $this->auction->fresh()->status);

        // With a bid on the lot the seller is stuck; an admin is not.
        $listing = Listing::factory()->auction()->create(['provider_id' => $this->seller->id]);
        $second = Auction::factory()->create(['listing_id' => $listing->id, 'seller_id' => $this->seller->id, 'starting_price' => 200]);
        Sanctum::actingAs($this->bidder);
        $this->postJson("/api/auctions/{$second->id}/bids", ['max_amount' => 300])->assertOk();
        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/auctions/{$second->id}/cancel")->assertForbidden();
    }

    public function test_an_admin_cancelling_a_lot_with_bids_notifies_bidders_and_watchers(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->bidder);
        $this->postJson("/api/auctions/{$this->auction->id}/bids", ['max_amount' => 300])->assertOk();
        Sanctum::actingAs($this->other);
        $this->postJson("/api/auctions/{$this->auction->id}/watch")->assertOk();

        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Admin->value);
        Sanctum::actingAs($admin);
        $this->patchJson("/api/auctions/{$this->auction->id}/cancel", ['reason' => 'Fraud report'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        Notification::assertSentTo($this->bidder, AuctionCancelledNotification::class);
        Notification::assertSentTo($this->other, AuctionCancelledNotification::class);
        Notification::assertNotSentTo($this->seller, AuctionCancelledNotification::class);

        $this->getJson('/api/admin/auctions?status=cancelled')->assertOk()->assertJsonCount(1, 'data');
    }
}
