<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\UserRole;
use App\Models\Auction;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Notifications\AuctionLiveNotification;
use App\Notifications\ListingApprovedNotification;
use App\Notifications\ListingSubmittedNotification;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Listing a lot: any verified member can, it waits for moderation as a draft,
 * approval starts the clock, and a running lot is frozen.
 */
class AuctionCreationTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected User $admin;

    protected Category $goodsCategory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->seller = User::factory()->create();
        $this->seller->assignRole(UserRole::Member->value);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
        $this->goodsCategory = Category::query()->where('type', 'goods')->firstOrFail();
    }

    /** Forget the acting user so the next request is anonymous. */
    protected function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    /** @param  array<string, mixed>  $overrides */
    protected function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'category_id' => $this->goodsCategory->id,
            'type' => 'goods',
            'sale_mode' => 'auction',
            'lot_grade' => 'reparable',
            'title' => 'MTZ Belarus 80, 2012',
            'description' => 'Yaxşı vəziyyətdə.',
            'quantity_available' => 1,
            'unit' => 'ədəd',
            'attributes' => [
                'make' => 'MTZ Belarus',
                'model' => '80',
                'year' => 2012,
                'hours' => 4800,
                'maintenance_history' => 'Mühərrik 2024-də təmir olunub.',
                'condition' => ['engine' => 'works', 'hydraulics' => 'repair'],
            ],
            'auction' => ['starting_price' => 300, 'duration_days' => 5],
        ], $overrides);
    }

    protected function createLot(array $overrides = []): Listing
    {
        Sanctum::actingAs($this->seller);
        $id = $this->postJson('/api/provider/listings', $this->payload($overrides))->assertCreated()->json('data.id');

        return Listing::findOrFail($id);
    }

    public function test_a_member_without_a_voen_can_list_a_lot(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->seller);

        $res = $this->postJson('/api/provider/listings', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.sale_mode', 'auction')
            ->assertJsonPath('data.price', null)
            ->assertJsonPath('data.approval_status', 'pending')
            ->assertJsonPath('data.auction.status', 'draft')
            ->assertJsonPath('data.auction.starting_price', 300)
            ->assertJsonPath('data.auction.duration_days', 5);

        $this->assertDatabaseHas('auctions', [
            'listing_id' => $res->json('data.id'),
            'seller_id' => $this->seller->id,
            'status' => 'draft',
        ]);
        Notification::assertSentTo($this->admin, ListingSubmittedNotification::class);

        // The same member still needs a VÖEN for an ordinary priced goods listing.
        $this->postJson('/api/provider/listings', $this->payload(['sale_mode' => 'fixed', 'price' => 10, 'auction' => null]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('voen');
    }

    public function test_only_goods_can_be_auctioned_and_params_are_validated(): void
    {
        Sanctum::actingAs($this->seller);

        $this->postJson('/api/provider/listings', $this->payload(['type' => 'rental']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('sale_mode');

        $this->postJson('/api/provider/listings', $this->payload(['auction' => ['starting_price' => 300, 'reserve_price' => 200, 'duration_days' => 5]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('auction.reserve_price');

        $this->postJson('/api/provider/listings', $this->payload(['auction' => ['starting_price' => 300, 'duration_days' => 4]]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('auction.duration_days');

        $this->postJson('/api/provider/listings', $this->payload(['auction' => null]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('auction');

        // Three markets buy three different things, so a lot must say which.
        $payload = $this->payload();
        unset($payload['lot_grade']);
        $this->postJson('/api/provider/listings', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('lot_grade');

        // The condition report only rates components buyers are told about.
        $this->postJson('/api/provider/listings', $this->payload([
            'attributes' => ['condition' => ['flux_capacitor' => 'works']],
        ]))->assertStatus(422)->assertJsonValidationErrors('attributes.condition.flux_capacitor');
    }

    public function test_a_lot_carries_the_machine_data_a_distant_buyer_needs(): void
    {
        $listing = $this->createLot();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/approve")->assertOk();

        $this->asGuest();
        $this->getJson("/api/listings/{$listing->id}")
            ->assertOk()
            ->assertJsonPath('data.lot_grade', 'reparable')
            ->assertJsonPath('data.attributes.make', 'MTZ Belarus')
            ->assertJsonPath('data.attributes.year', 2012)
            ->assertJsonPath('data.attributes.hours', 4800)
            ->assertJsonPath('data.attributes.condition.engine', 'works')
            ->assertJsonPath('data.attributes.condition.hydraulics', 'repair');
    }

    public function test_a_draft_is_hidden_from_everyone_but_the_seller(): void
    {
        $listing = Listing::factory()->auction()->pending()->create(['provider_id' => $this->seller->id]);
        $auction = Auction::factory()->draft()->create(['listing_id' => $listing->id, 'seller_id' => $this->seller->id]);

        $this->getJson("/api/auctions/{$auction->id}")->assertNotFound();
        $this->getJson('/api/auctions?status=all')->assertOk()->assertJsonCount(0, 'data');

        Sanctum::actingAs($this->seller);
        $this->getJson("/api/auctions/{$auction->id}")->assertOk()->assertJsonPath('data.status', 'draft');
    }

    public function test_approval_starts_the_clock_for_the_chosen_duration(): void
    {
        Notification::fake();
        $listing = $this->createLot();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.auction.status', 'live');

        $auction = $listing->latestAuction()->first();
        $this->assertSame(AuctionStatus::Live, $auction->status);
        $this->assertEqualsWithDelta(now()->addDays(5)->getTimestamp(), $auction->ends_at->getTimestamp(), 5);
        $this->assertTrue($auction->original_ends_at->equalTo($auction->ends_at));

        Notification::assertSentTo($this->seller, AuctionLiveNotification::class);
        Notification::assertNotSentTo($this->seller, ListingApprovedNotification::class);

        // Now public, and a guest can read it.
        $this->asGuest();
        $this->getJson('/api/auctions')->assertOk()->assertJsonPath('data.0.id', $auction->id);
    }

    public function test_a_scheduled_start_waits_then_goes_live_on_the_tick(): void
    {
        $listing = $this->createLot(['auction' => ['starting_price' => 300, 'duration_days' => 3, 'scheduled_start_at' => now()->addDays(2)->toIso8601String()]]);

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/approve")->assertOk();
        $auction = $listing->latestAuction()->first();
        $this->assertSame(AuctionStatus::Scheduled, $auction->status);

        $this->artisan('auctions:close-due');
        $this->assertSame(AuctionStatus::Scheduled, $auction->fresh()->status);

        $this->travelTo(now()->addDays(2)->addMinute());
        $this->artisan('auctions:close-due')->assertSuccessful();
        $auction->refresh();
        $this->assertSame(AuctionStatus::Live, $auction->status);
        $this->assertEqualsWithDelta(now()->addDays(3)->getTimestamp(), $auction->ends_at->getTimestamp(), 120);
    }

    public function test_auction_lots_stay_out_of_the_marketplace_feed(): void
    {
        $listing = $this->createLot();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/approve")->assertOk();

        $this->asGuest();
        $ids = collect($this->getJson('/api/listings')->assertOk()->json('data'))->pluck('id');
        $this->assertFalse($ids->contains($listing->id));
    }

    public function test_a_lot_cannot_be_ordered_directly(): void
    {
        $listing = $this->createLot();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/approve")->assertOk();

        $buyer = User::factory()->create();
        $buyer->assignRole(UserRole::Member->value);
        Sanctum::actingAs($buyer);
        $this->postJson('/api/bookings', ['listing_id' => $listing->id, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonValidationErrors('listing_id');
    }

    public function test_a_running_lot_is_frozen_and_a_draft_is_not(): void
    {
        $listing = $this->createLot();

        // Draft: edits (including the auction terms) are fine.
        Sanctum::actingAs($this->seller);
        $this->putJson("/api/provider/listings/{$listing->id}", $this->payload(['title' => 'MTZ Belarus 82', 'auction' => ['starting_price' => 350, 'duration_days' => 7]]))
            ->assertOk()
            ->assertJsonPath('data.title', 'MTZ Belarus 82')
            ->assertJsonPath('data.auction.starting_price', 350)
            ->assertJsonPath('data.auction.duration_days', 7);

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/approve")->assertOk();

        Sanctum::actingAs($this->seller);
        $this->putJson("/api/provider/listings/{$listing->id}", $this->payload(['title' => 'Changed']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('listing');
    }

    public function test_a_lot_with_bids_cannot_be_deleted_and_a_draft_can(): void
    {
        $listing = $this->createLot();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/approve")->assertOk();
        $auction = $listing->latestAuction()->first();

        $bidder = User::factory()->create();
        $bidder->assignRole(UserRole::Member->value);
        Sanctum::actingAs($bidder);
        $this->postJson("/api/auctions/{$auction->id}/bids", ['max_amount' => 300])->assertOk();

        Sanctum::actingAs($this->seller);
        $this->deleteJson("/api/provider/listings/{$listing->id}")->assertStatus(422);

        $draft = $this->createLot(['title' => 'Draft lot']);
        $this->deleteJson("/api/provider/listings/{$draft->id}")->assertNoContent();
        $this->assertSame(AuctionStatus::Cancelled, Auction::where('listing_id', $draft->id)->first()->status);
    }

    public function test_rejection_keeps_the_draft_for_a_resubmission(): void
    {
        $listing = $this->createLot();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/reject", ['reason' => 'Şəkil əlavə edin'])->assertOk();
        $this->assertSame(AuctionStatus::Draft, $listing->latestAuction()->first()->status);

        // Fix, resubmit, approve: the same run starts.
        Sanctum::actingAs($this->seller);
        $this->putJson("/api/provider/listings/{$listing->id}", $this->payload(['description' => 'Şəkillər əlavə edildi']))->assertOk();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/approve")->assertOk()->assertJsonPath('data.auction.status', 'live');
        $this->assertSame(1, Auction::where('listing_id', $listing->id)->count());
    }
}
