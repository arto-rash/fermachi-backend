<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\UserRole;
use App\Events\BidPlaced;
use App\Models\Auction;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\AuctionOutbidNotification;
use App\Services\Auction\AuctionEngine;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Proxy bidding: a bidder names a ceiling, the engine bids the minimum needed
 * to lead and answers challengers up to it. Ties go to the earlier ceiling,
 * ceilings only rise, late bids extend the close.
 */
class AuctionBiddingTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected User $a;

    protected User $b;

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

        $listing = Listing::factory()->auction()->create(['provider_id' => $this->seller->id]);
        $this->auction = Auction::factory()->create([
            'listing_id' => $listing->id,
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

    /** Forget the acting user so the next request is anonymous. */
    protected function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    protected function bid(User $who, int $max)
    {
        Sanctum::actingAs($who);

        return $this->postJson("/api/auctions/{$this->auction->id}/bids", ['max_amount' => $max]);
    }

    /** @return array<int, array{alias: int, amount: float, kind: string}> */
    protected function history(): array
    {
        return $this->auction->bids()->get()
            ->map(fn ($b) => ['alias' => $b->alias_no, 'amount' => (float) $b->amount, 'kind' => $b->kind->value])
            ->all();
    }

    public function test_first_bid_lands_at_the_starting_price(): void
    {
        $this->bid($this->a, 1000)
            ->assertOk()
            ->assertJsonPath('data.current_price', 500)
            ->assertJsonPath('data.min_next_bid', 525)
            ->assertJsonPath('data.bid_count', 1)
            ->assertJsonPath('data.bidder_count', 1)
            ->assertJsonPath('data.leading_alias_no', 1)
            ->assertJsonPath('data.my_alias_no', 1)
            ->assertJsonPath('data.my_max_bid', 1000)
            ->assertJsonPath('data.am_leading', true)
            ->assertJsonPath('outcome.reason', 'leading');
    }

    public function test_higher_max_takes_the_lead_one_increment_over_the_previous_max(): void
    {
        Notification::fake();
        $this->bid($this->a, 1000)->assertOk();

        $this->bid($this->b, 1200)
            ->assertOk()
            ->assertJsonPath('data.current_price', 1050)   // 1000 + inc(1000) = 50
            ->assertJsonPath('data.leading_alias_no', 2)
            ->assertJsonPath('data.am_leading', true)
            ->assertJsonPath('data.bid_count', 3);

        $this->assertSame([
            ['alias' => 1, 'amount' => 500.0, 'kind' => 'bid'],
            ['alias' => 1, 'amount' => 1000.0, 'kind' => 'auto'],
            ['alias' => 2, 'amount' => 1050.0, 'kind' => 'bid'],
        ], $this->history());

        Notification::assertSentTo($this->a, AuctionOutbidNotification::class);
        Notification::assertNotSentTo($this->b, AuctionOutbidNotification::class);
    }

    public function test_lower_max_is_answered_by_the_leaders_proxy(): void
    {
        Notification::fake();
        $this->bid($this->a, 1000)->assertOk();

        $this->bid($this->b, 800)
            ->assertOk()
            ->assertJsonPath('data.current_price', 825)    // 800 + inc(800) = 25
            ->assertJsonPath('data.leading_alias_no', 1)
            ->assertJsonPath('data.am_leading', false)
            ->assertJsonPath('outcome.reason', 'outbid');

        $this->assertSame([
            ['alias' => 1, 'amount' => 500.0, 'kind' => 'bid'],
            ['alias' => 2, 'amount' => 800.0, 'kind' => 'bid'],
            ['alias' => 1, 'amount' => 825.0, 'kind' => 'auto'],
        ], $this->history());

        // The leader was never displaced, so nobody is told they were outbid.
        Notification::assertNothingSent();
    }

    public function test_equal_max_keeps_the_earlier_bidder_in_the_lead(): void
    {
        $this->bid($this->a, 1000)->assertOk();

        $this->bid($this->b, 1000)
            ->assertOk()
            ->assertJsonPath('data.current_price', 1000)
            ->assertJsonPath('data.leading_alias_no', 1)
            ->assertJsonPath('outcome.reason', 'tie_lost');
    }

    public function test_leader_can_raise_own_max_without_changing_the_price(): void
    {
        $this->bid($this->a, 1000)->assertOk();

        $this->bid($this->a, 1500)
            ->assertOk()
            ->assertJsonPath('data.current_price', 500)
            ->assertJsonPath('data.bid_count', 1)
            ->assertJsonPath('data.my_max_bid', 1500)
            ->assertJsonPath('outcome.reason', 'raised');
    }

    public function test_max_can_never_be_lowered(): void
    {
        $this->bid($this->a, 1000)->assertOk();

        $this->bid($this->a, 900)
            ->assertStatus(422)
            ->assertJsonPath('code', 'max_not_higher')
            ->assertJsonPath('current_max', 1000);
    }

    public function test_bid_below_min_next_bid_is_rejected_with_the_minimum(): void
    {
        $this->bid($this->a, 1000)->assertOk();

        $this->bid($this->b, 510)
            ->assertStatus(422)
            ->assertJsonPath('code', 'bid_too_low')
            ->assertJsonPath('min_next_bid', 525);
    }

    public function test_increment_table_scales_with_the_price(): void
    {
        foreach ([
            0 => 5, 99 => 5, 100 => 10, 499 => 10, 500 => 25, 999 => 25, 1000 => 50, 4999 => 50,
            5000 => 100, 9999 => 100, 10000 => 250, 24999 => 250, 25000 => 500, 49999 => 500, 50000 => 1000, 250000 => 1000,
        ] as $price => $expected) {
            $this->assertSame($expected, Auction::incrementFor((float) $price), "increment at {$price}");
        }
    }

    public function test_bids_must_be_whole_manat(): void
    {
        $this->bid($this->a, 0)->assertStatus(422)->assertJsonValidationErrors('max_amount');
        Sanctum::actingAs($this->a);
        $this->postJson("/api/auctions/{$this->auction->id}/bids", ['max_amount' => 600.5])
            ->assertStatus(422)
            ->assertJsonValidationErrors('max_amount');
    }

    public function test_seller_cannot_bid_on_their_own_lot(): void
    {
        $this->bid($this->seller, 1000)->assertForbidden();
    }

    public function test_unverified_phone_cannot_bid(): void
    {
        $this->a->forceFill(['phone_verified_at' => null])->save();

        $this->bid($this->a, 1000)
            ->assertForbidden()
            ->assertJsonPath('code', 'phone_unverified');
    }

    public function test_admin_cannot_bid(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Admin->value);

        $this->bid($admin, 1000)->assertForbidden();
    }

    public function test_bid_after_the_close_is_rejected(): void
    {
        $this->auction->update(['ends_at' => now()->subSecond()]);

        // 422 with a code, not a bare 403: the client re-reads the lot and
        // shows the outcome rather than an unexplained refusal.
        $this->bid($this->a, 1000)
            ->assertStatus(422)
            ->assertJsonPath('code', 'auction_ended');
    }

    public function test_bidding_on_a_lot_that_is_not_live_is_rejected(): void
    {
        $this->auction->update(['status' => AuctionStatus::Unsold->value]);

        $this->bid($this->a, 1000)
            ->assertStatus(422)
            ->assertJsonPath('code', 'auction_not_live');
    }

    public function test_late_bid_extends_the_close(): void
    {
        $this->auction->update(['ends_at' => now()->addSeconds(60)]);

        $res = $this->bid($this->a, 1000)
            ->assertOk()
            ->assertJsonPath('outcome.extended', true)
            ->assertJsonPath('data.extension_count', 1)
            ->assertJsonPath('data.is_extended', true);

        $endsAt = new \DateTimeImmutable($res->json('data.ends_at'));
        $this->assertEqualsWithDelta(now()->addMinutes(2)->getTimestamp(), $endsAt->getTimestamp(), 5);
    }

    public function test_a_bid_is_broadcast_on_the_public_auction_channel(): void
    {
        Event::fake([BidPlaced::class]);

        $this->bid($this->a, 1000)->assertOk();

        Event::assertDispatched(BidPlaced::class, function (BidPlaced $e) {
            $channels = array_map(fn ($c) => $c->name, $e->broadcastOn());

            return $channels === ['auction.'.$this->auction->id]
                && $e->broadcastWith()['current_price'] === 500.0
                && $e->broadcastWith()['leading_alias_no'] === 1
                && ! array_key_exists('bidder_id', $e->broadcastWith()['last_bid']);
        });
    }

    public function test_hidden_fields_never_leak_to_other_viewers(): void
    {
        $this->auction->update(['reserve_price' => 900]);
        app(AuctionEngine::class)->placeBid($this->auction, $this->a, 700);

        // A guest gets no viewer block at all.
        $guest = $this->getJson("/api/auctions/{$this->auction->id}")->assertOk();
        $this->assertArrayNotHasKey('my_max_bid', $guest->json('data'));
        $this->assertArrayNotHasKey('reserve_price', $guest->json('data'));

        // Another member sees aliases only, no reserve value, no ceilings.
        Sanctum::actingAs($this->b);
        $view = $this->getJson("/api/auctions/{$this->auction->id}")->assertOk();
        $this->assertArrayNotHasKey('reserve_price', $view->json('data'));
        $this->assertNull($view->json('data.my_max_bid'));
        $this->assertFalse($view->json('data.am_leading'));
        $this->assertTrue($view->json('data.has_reserve'));
        $this->assertFalse($view->json('data.reserve_met'));

        $bids = $this->getJson("/api/auctions/{$this->auction->id}/bids")->assertOk();
        $this->assertArrayNotHasKey('bidder_id', $bids->json('data.0'));
        $this->assertArrayNotHasKey('max_amount', $bids->json('data.0'));
        $this->assertSame(1, $bids->json('data.0.alias_no'));

        // The seller does see their reserve.
        Sanctum::actingAs($this->seller);
        $this->getJson("/api/auctions/{$this->auction->id}")
            ->assertOk()
            ->assertJsonPath('data.reserve_price', 900);
    }

    public function test_a_max_that_meets_the_hidden_reserve_lifts_the_price_to_it(): void
    {
        $this->auction->update(['reserve_price' => 900]);

        $this->bid($this->a, 1000)
            ->assertOk()
            ->assertJsonPath('data.current_price', 900)
            ->assertJsonPath('data.reserve_met', true)
            ->assertJsonPath('data.bid_count', 2);

        $this->assertSame([
            ['alias' => 1, 'amount' => 500.0, 'kind' => 'bid'],
            ['alias' => 1, 'amount' => 900.0, 'kind' => 'auto'],
        ], $this->history());
    }
}
