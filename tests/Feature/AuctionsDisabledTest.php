<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\UserRole;
use App\Jobs\CloseAuction;
use App\Models\Auction;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Services\Auction\AuctionEngine;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * HƏRRAC (disabled): auctions are switched off and frozen (FLOWS.md →
 * "Hərrac (disabled)"). Nothing creates, shows or closes a lot. Delete this
 * test when auctions come back.
 */
class AuctionsDisabledTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
        $this->seller = User::factory()->create();
        $this->seller->assignRole(UserRole::Member->value);
    }

    /** @return array<string, mixed> */
    private function lot(): array
    {
        return [
            'category_id' => Category::query()->where('type', 'goods')->firstOrFail()->id,
            'type' => 'goods',
            'sale_mode' => 'auction',
            'lot_grade' => 'reparable',
            'title' => 'MTZ Belarus 80, 2012',
            'quantity_available' => 1,
            'unit' => 'ədəd',
            'auction' => ['starting_price' => 500, 'duration_days' => 7],
        ];
    }

    public function test_nobody_can_list_a_lot(): void
    {
        Sanctum::actingAs($this->seller);
        $this->postJson('/api/provider/listings', $this->lot())->assertUnprocessable()->assertJsonValidationErrors('sale_mode');

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/admin/listings', $this->lot() + ['provider_id' => $this->seller->id])
            ->assertUnprocessable()->assertJsonValidationErrors('sale_mode');
    }

    public function test_lots_and_their_endpoints_are_gone(): void
    {
        $auction = Auction::factory()->create();

        $this->getJson('/api/auctions')->assertNotFound();
        $this->getJson("/api/auctions/{$auction->id}")->assertNotFound();
        $this->getJson('/api/auction-events')->assertNotFound();
        $this->getJson("/api/listings/{$auction->listing_id}")->assertNotFound();

        Sanctum::actingAs($this->seller);
        $this->postJson("/api/auctions/{$auction->id}/bids", ['max_amount' => 600])->assertNotFound();
    }

    public function test_a_live_lot_stays_frozen(): void
    {
        $auction = Auction::factory()->create(['ends_at' => now()->subMinute()]);

        (new CloseAuction($auction->id))->handle(app(AuctionEngine::class));
        $this->artisan('schedule:list')->doesntExpectOutputToContain('auctions:close-due');

        $this->assertSame(AuctionStatus::Live, $auction->fresh()->status);
    }

    public function test_approving_a_pending_lot_does_not_start_it(): void
    {
        $listing = Listing::factory()->auction()->pending()->create(['provider_id' => $this->seller->id]);
        $auction = Auction::factory()->draft()->create(['listing_id' => $listing->id]);

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/approve")->assertOk();

        $this->assertSame(AuctionStatus::Draft, $auction->fresh()->status);
    }
}
