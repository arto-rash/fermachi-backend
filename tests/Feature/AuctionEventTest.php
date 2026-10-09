<?php

namespace Tests\Feature;

use App\Enums\AuctionEventStatus;
use App\Enums\AuctionStatus;
use App\Enums\UserRole;
use App\Models\Auction;
use App\Models\AuctionEvent;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Sales: the dated catalogue lots belong to. Publishing one starts the
 * countdown and opens its lots for advance bids; the lots fall in their
 * numbered turn on the sale date.
 */
class AuctionEventTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
        $this->seller = User::factory()->create();
        $this->seller->assignRole(UserRole::Member->value);
    }

    protected function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    /** A draft sale with two approved lots waiting in it. */
    protected function saleWithLots(int $lots = 2): AuctionEvent
    {
        $event = AuctionEvent::factory()->draft()->create([
            'title' => 'Payız texnika hərracı, Gəncə',
            'ends_at' => now()->addDays(60),
            'lot_interval_seconds' => 60,
        ]);

        for ($i = 0; $i < $lots; $i++) {
            $listing = Listing::factory()->auction()->create(['provider_id' => $this->seller->id]);
            Auction::factory()->draft()->create([
                'listing_id' => $listing->id,
                'seller_id' => $this->seller->id,
                'event_id' => $event->id,
                'starting_price' => 500,
                'duration_days' => null,
            ]);
        }

        return $event;
    }

    public function test_a_draft_sale_is_invisible_until_it_is_published(): void
    {
        $event = $this->saleWithLots();

        $this->asGuest();
        $this->getJson('/api/auction-events')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/auction-events/{$event->slug}")->assertNotFound();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/auction-events/{$event->id}/publish")
            ->assertOk()
            ->assertJsonPath('data.status', 'scheduled');

        $this->asGuest();
        $this->getJson('/api/auction-events')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $event->slug)
            ->assertJsonPath('data.0.lot_count', 2);
    }

    public function test_publishing_opens_every_lot_for_advance_bids_in_its_numbered_turn(): void
    {
        $event = $this->saleWithLots(3);

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/auction-events/{$event->id}/publish")->assertOk();

        $lots = $event->auctions()->orderBy('id')->get();
        $this->assertSame([1, 2, 3], $lots->pluck('lot_number')->all());

        foreach ($lots as $lot) {
            // Bidding is collected from now, two months before the sale.
            $this->assertSame(AuctionStatus::Live, $lot->status);
            $this->assertTrue($lot->starts_at->isPast());
            // One minute apart, so the endgame can actually be bid.
            $this->assertEqualsWithDelta(
                $event->ends_at->copy()->addSeconds(($lot->lot_number - 1) * 60)->getTimestamp(),
                $lot->ends_at->getTimestamp(),
                2,
            );
        }
    }

    public function test_the_sale_page_counts_down_and_lists_its_lots(): void
    {
        $event = $this->saleWithLots(2);
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/auction-events/{$event->id}/publish")->assertOk();

        $this->asGuest();
        $show = $this->getJson("/api/auction-events/{$event->slug}")->assertOk();
        $this->assertGreaterThan(0, $show->json('data.seconds_until_start'));
        $this->assertGreaterThan(0, $show->json('data.seconds_until_end'));
        $this->assertNotNull($show->json('data.server_time'));

        $this->getJson("/api/auction-events/{$event->slug}/lots")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.lot_number', 1)
            ->assertJsonPath('data.0.event.slug', $event->slug);
    }

    public function test_moving_the_sale_date_moves_every_lot_with_it(): void
    {
        $event = $this->saleWithLots(2);
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/auction-events/{$event->id}/publish")->assertOk();

        $newEnd = now()->addDays(90);
        $this->patchJson("/api/admin/auction-events/{$event->id}", [
            'starts_at' => $newEnd->copy()->subHour()->toIso8601String(),
            'ends_at' => $newEnd->toIso8601String(),
        ])->assertOk();

        foreach ($event->auctions()->orderBy('lot_number')->get() as $lot) {
            $this->assertEqualsWithDelta(
                $newEnd->copy()->addSeconds(($lot->lot_number - 1) * 60)->getTimestamp(),
                $lot->fresh()->ends_at->getTimestamp(),
                2,
            );
        }
    }

    public function test_the_sale_opens_on_the_day_and_closes_once_the_last_lot_falls(): void
    {
        $event = $this->saleWithLots(1);
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/auction-events/{$event->id}/publish")->assertOk();

        $this->travelTo(now()->addDays(60)->addMinute());
        $this->artisan('auctions:close-due')->assertSuccessful();

        $event->refresh();
        // One pass opens the room and closes the lot; the sale itself is
        // wrapped up on the next tick, once nothing is left running.
        $this->assertContains($event->status, [AuctionEventStatus::Live, AuctionEventStatus::Closed]);
        $this->artisan('auctions:close-due')->assertSuccessful();
        $this->assertSame(AuctionEventStatus::Closed, $event->fresh()->status);
        $this->assertSame(AuctionStatus::Unsold, $event->auctions()->first()->status);
    }

    public function test_a_lot_in_a_sale_needs_no_duration_of_its_own(): void
    {
        $event = AuctionEvent::factory()->create(['ends_at' => now()->addDays(60)]);
        $category = \App\Models\Category::query()->where('type', 'goods')->firstOrFail();

        Sanctum::actingAs($this->seller);
        $res = $this->postJson('/api/provider/listings', [
            'category_id' => $category->id,
            'type' => 'goods',
            'sale_mode' => 'auction',
            'lot_grade' => 'parts',
            'title' => 'Qoşqu, 2 oxlu',
            'quantity_available' => 1,
            'unit' => 'ədəd',
            'auction' => ['starting_price' => 200, 'event_id' => $event->id],
        ])->assertCreated();

        $auction = Auction::findOrFail($res->json('data.auction.id'));
        $this->assertSame($event->id, $auction->event_id);
        $this->assertNull($auction->duration_days);

        // Approval opens it for advance bids on the sale's clock.
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$res->json('data.id')}/approve")->assertOk();
        $auction->refresh();
        $this->assertSame(AuctionStatus::Live, $auction->status);
        $this->assertEqualsWithDelta($event->ends_at->getTimestamp(), $auction->ends_at->getTimestamp(), 2);
    }

    public function test_lots_can_be_filtered_by_what_they_are_worth_buying_for(): void
    {
        $event = $this->saleWithLots(0);
        foreach (['reparable', 'parts', 'scrap'] as $i => $grade) {
            $listing = Listing::factory()->auction()->create([
                'provider_id' => $this->seller->id,
                'lot_grade' => $grade,
            ]);
            Auction::factory()->inEvent($event, $i + 1)->create([
                'listing_id' => $listing->id,
                'seller_id' => $this->seller->id,
            ]);
        }
        $event->update(['status' => AuctionEventStatus::Scheduled->value]);

        $this->asGuest();
        $this->getJson("/api/auction-events/{$event->slug}/lots?grade=scrap")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.listing.lot_grade', 'scrap');

        $this->getJson('/api/auctions?grade=parts')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}
