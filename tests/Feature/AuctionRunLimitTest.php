<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\UserRole;
use App\Models\Auction;
use App\Models\AuctionEvent;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Services\Auction\AuctionEngine;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A product may go to auction three times: the first run plus two relists.
 * The count is claimed when a run starts, so an abandoned draft costs nothing,
 * and only an admin's grant gets a lot past the limit.
 */
class AuctionRunLimitTest extends TestCase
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
        Notification::fake();

        $this->seller = User::factory()->create();
        $this->seller->assignRole(UserRole::Member->value);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
        $this->goodsCategory = Category::query()->where('type', 'goods')->firstOrFail();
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
            'quantity_available' => 1,
            'unit' => 'ədəd',
            'auction' => ['starting_price' => 300, 'duration_days' => 5],
        ], $overrides);
    }

    /** A lot submitted and approved, i.e. run 1 in progress. */
    protected function liveLot(): Listing
    {
        Sanctum::actingAs($this->seller);
        $id = $this->postJson('/api/provider/listings', $this->payload())->assertCreated()->json('data.id');

        Sanctum::actingAs($this->admin);
        // The approve response must already count the run it just started.
        $this->patchJson("/api/admin/listings/{$id}/approve")
            ->assertOk()
            ->assertJsonPath('data.auction_runs_used', 1);

        return Listing::findOrFail($id);
    }

    /** Cancel the current run and put it up again, as the seller. */
    protected function cancelAndRelist(Listing $listing): \Illuminate\Testing\TestResponse
    {
        $auction = $listing->auctions()->latest('id')->firstOrFail();
        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/auctions/{$auction->id}/cancel")->assertOk();

        return $this->patchJson("/api/auctions/{$auction->id}/relist");
    }

    public function test_approval_claims_the_first_attempt(): void
    {
        $listing = $this->liveLot();

        $this->assertSame(1, (int) $listing->fresh()->auction_runs_used);
        $this->assertSame(1, (int) $listing->auctions()->latest('id')->first()->run_no);
    }

    public function test_a_lot_runs_three_times_and_the_fourth_is_refused(): void
    {
        $listing = $this->liveLot();

        $this->cancelAndRelist($listing)->assertCreated();
        $this->cancelAndRelist($listing)->assertCreated();
        $this->assertSame(3, (int) $listing->fresh()->auction_runs_used);

        $this->cancelAndRelist($listing)
            ->assertStatus(422)
            ->assertJsonPath('code', 'auction_run_limit')
            ->assertJsonPath('runs_used', 3)
            ->assertJsonPath('runs_allowed', 3);

        // The refusal leaves no stranded draft holding the listing hostage.
        $this->assertSame(3, Auction::where('listing_id', $listing->id)->count());
    }

    public function test_an_abandoned_draft_does_not_cost_an_attempt(): void
    {
        Sanctum::actingAs($this->seller);
        $id = $this->postJson('/api/provider/listings', $this->payload())->assertCreated()->json('data.id');

        // Change of heart before approval: back to a fixed price.
        $this->patchJson("/api/provider/listings/{$id}", [
            'category_id' => $this->goodsCategory->id,
            'type' => 'goods',
            'sale_mode' => 'fixed',
            'title' => 'MTZ Belarus 80, 2012',
            'price' => 9000,
            'price_unit' => 'per_item',
        ])->assertOk();

        $this->assertSame(0, (int) Listing::findOrFail($id)->auction_runs_used);
        $this->assertSame(0, Auction::where('listing_id', $id)->count());
    }

    public function test_an_admin_is_refused_at_the_cap_too(): void
    {
        $listing = $this->liveLot();
        $this->cancelAndRelist($listing)->assertCreated();
        $this->cancelAndRelist($listing)->assertCreated();

        $auction = $listing->auctions()->latest('id')->firstOrFail();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/auctions/{$auction->id}/cancel")->assertOk();

        // The admin bypasses the policy, but not the engine: the way past the
        // limit is to grant attempts, which is recorded.
        $this->patchJson("/api/auctions/{$auction->id}/relist")
            ->assertStatus(422)
            ->assertJsonPath('code', 'auction_run_limit');
    }

    public function test_an_admin_can_grant_another_attempt(): void
    {
        $listing = $this->liveLot();
        $this->cancelAndRelist($listing)->assertCreated();
        $this->cancelAndRelist($listing)->assertCreated();
        $this->cancelAndRelist($listing)->assertStatus(422);

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/auction-runs", ['allowed' => 4])
            ->assertOk()
            ->assertJsonPath('data.auction_runs_allowed', 4);

        $this->assertSame($this->admin->id, $listing->fresh()->auction_runs_granted_by);
        $this->assertNotNull($listing->fresh()->auction_runs_granted_at);

        $auction = $listing->auctions()->latest('id')->firstOrFail();
        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/auctions/{$auction->id}/relist")->assertCreated();
        $this->assertSame(4, (int) $listing->fresh()->auction_runs_used);
    }

    public function test_only_an_admin_may_grant_attempts(): void
    {
        $listing = $this->liveLot();
        Sanctum::actingAs($this->seller);

        $this->patchJson("/api/admin/listings/{$listing->id}/auction-runs", ['allowed' => 9])
            ->assertForbidden();
    }

    public function test_a_grant_can_be_taken_back_to_the_house_limit(): void
    {
        $listing = $this->liveLot();
        Sanctum::actingAs($this->admin);

        $this->patchJson("/api/admin/listings/{$listing->id}/auction-runs", ['allowed' => 7])->assertOk();
        $this->patchJson("/api/admin/listings/{$listing->id}/auction-runs", ['allowed' => null])
            ->assertOk()
            ->assertJsonPath('data.auction_runs_allowed', 3);

        $this->assertNull($listing->fresh()->auction_runs_granted_by);
    }

    public function test_approving_an_exhausted_lot_is_refused_and_leaves_it_pending(): void
    {
        $listing = $this->liveLot();
        $this->cancelAndRelist($listing)->assertCreated();
        $this->cancelAndRelist($listing)->assertCreated();

        // Drain the listing back to pending with a spare draft on it.
        $auction = $listing->auctions()->latest('id')->firstOrFail();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/auctions/{$auction->id}/cancel")->assertOk();
        $listing->update(['approval_status' => 'pending']);
        Auction::create([
            'listing_id' => $listing->id,
            'seller_id' => $this->seller->id,
            'status' => AuctionStatus::Draft->value,
            'starting_price' => 300,
            'duration_days' => 5,
        ]);

        $this->patchJson("/api/admin/listings/{$listing->id}/approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'auction_run_limit');

        $this->assertSame('pending', $listing->fresh()->approval_status->value);
    }

    public function test_starting_the_same_run_twice_claims_one_attempt(): void
    {
        $listing = $this->liveLot();
        $auction = $listing->auctions()->latest('id')->firstOrFail();

        app(AuctionEngine::class)->start($auction);
        app(AuctionEngine::class)->start($auction->fresh());

        $this->assertSame(1, (int) $listing->fresh()->auction_runs_used);
    }

    public function test_publishing_a_sale_claims_one_attempt_per_lot(): void
    {
        $event = AuctionEvent::factory()->create();
        $lots = [];
        foreach (range(1, 2) as $i) {
            Sanctum::actingAs($this->seller);
            $id = $this->postJson('/api/provider/listings', $this->payload([
                'title' => "Lot {$i}",
                'auction' => ['starting_price' => 300, 'duration_days' => null, 'event_id' => $event->id],
            ]))->assertCreated()->json('data.id');
            Sanctum::actingAs($this->admin);
            $this->patchJson("/api/admin/listings/{$id}/approve")->assertOk();
            $lots[] = $id;
        }

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/auction-events/{$event->id}/publish")->assertOk();
        // A second publish must not charge the lots again.
        $this->patchJson("/api/admin/auction-events/{$event->id}/publish")->assertOk();

        foreach ($lots as $id) {
            $this->assertSame(1, (int) Listing::findOrFail($id)->auction_runs_used);
        }
    }

    public function test_the_attempt_count_is_for_the_seller_and_admin_only(): void
    {
        $listing = $this->liveLot();
        $auction = $listing->auctions()->latest('id')->firstOrFail();
        $stranger = User::factory()->create();
        $stranger->assignRole(UserRole::Member->value);

        Sanctum::actingAs($this->seller);
        $this->getJson("/api/auctions/{$auction->id}")
            ->assertOk()
            ->assertJsonPath('data.run_no', 1)
            ->assertJsonPath('data.runs_used', 1)
            ->assertJsonPath('data.runs_allowed', 3);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/auctions/{$auction->id}")->assertOk()->assertJsonPath('data.runs_used', 1);

        Sanctum::actingAs($stranger);
        $this->getJson("/api/auctions/{$auction->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.runs_used')
            ->assertJsonMissingPath('data.run_no');

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/auctions/{$auction->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.runs_used');
    }

    public function test_the_relist_button_goes_away_at_the_cap(): void
    {
        $listing = $this->liveLot();
        $this->cancelAndRelist($listing)->assertCreated();
        $this->cancelAndRelist($listing)->assertCreated();

        $auction = $listing->auctions()->latest('id')->firstOrFail();
        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/auctions/{$auction->id}/cancel")->assertOk();

        $this->getJson("/api/auctions/{$auction->id}")
            ->assertOk()
            ->assertJsonPath('data.can_relist', false);
    }
}
