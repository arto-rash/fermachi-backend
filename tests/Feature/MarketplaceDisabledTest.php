<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Farm;
use App\Models\Listing;
use App\Models\User;
use App\Services\Ai\AiService;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * MARKET (disabled): while Fermachi is a tractor-sharing app the general
 * marketplace is switched off (FLOWS.md "Marketplace (disabled)"). Nothing
 * lists, browses, orders, claims or sells; orders that already exist can
 * still finish. The rest of the suite runs with MARKET_ENABLED=true so the
 * dormant code stays covered; this class boots the app with it off, the way
 * production runs. Delete it when the marketplace comes back.
 */
class MarketplaceDisabledTest extends TestCase
{
    use RefreshDatabase;

    protected User $buyer;

    protected User $seller;

    public function createApplication()
    {
        // Routes and the schedule read the switch once, at boot.
        $this->setMarketEnv('false');
        try {
            return parent::createApplication();
        } finally {
            $this->setMarketEnv('true');
        }
    }

    private function setMarketEnv(string $value): void
    {
        putenv("MARKET_ENABLED={$value}");
        $_ENV['MARKET_ENABLED'] = $value;
        $_SERVER['MARKET_ENABLED'] = $value;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        $this->buyer = $this->member();
        $this->seller = $this->member();
    }

    private function member(): User
    {
        $u = User::factory()->create(['phone_verified_at' => now()]);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    public function test_the_switch_is_off(): void
    {
        $this->assertFalse(config('marketplace.market_enabled'));
    }

    public function test_nobody_can_browse_list_order_claim_or_sell(): void
    {
        $listing = Listing::factory()->create(['provider_id' => $this->seller->id]);

        $this->getJson('/api/listings')->assertNotFound();
        $this->getJson("/api/listings/{$listing->id}")->assertNotFound();
        $this->getJson("/api/listings/{$listing->id}/contact")->assertNotFound();

        Sanctum::actingAs($this->seller);
        $this->getJson('/api/provider/listings')->assertNotFound();
        $this->postJson('/api/provider/listings', ['title' => 'MTZ 80'])->assertNotFound();
        $this->patchJson("/api/provider/listings/{$listing->id}", ['title' => 'x'])->assertNotFound();
        $this->deleteJson("/api/provider/listings/{$listing->id}")->assertNotFound();
        $this->postJson("/api/provider/listings/{$listing->id}/premium")->assertNotFound();
        $this->getJson('/api/seller-profile')->assertNotFound();
        $this->putJson('/api/seller-profile', ['business_name' => 'x'])->assertNotFound();
        $this->postJson('/api/uploads/video')->assertNotFound();
        $this->getJson('/api/requests/open')->assertNotFound();

        Sanctum::actingAs($this->buyer);
        $this->postJson('/api/bookings', [
            'listing_id' => $listing->id,
            'farm_id' => Farm::factory()->create(['user_id' => $this->buyer->id])->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
        ])->assertStatus(405); // GET /bookings exists; posting to it does not.
        $this->assertSame(0, Booking::count());

        $open = Booking::factory()->create(['customer_id' => $this->seller->id, 'listing_id' => null, 'provider_id' => null]);
        $this->patchJson("/api/bookings/{$open->id}/claim")->assertNotFound();
        $this->patchJson("/api/bookings/{$open->id}/propose-price", ['price' => 10])->assertNotFound();
        $this->patchJson("/api/bookings/{$open->id}/agree-price")->assertNotFound();
    }

    public function test_admins_have_no_listing_queue(): void
    {
        $admin = $this->member();
        $admin->assignRole(UserRole::Admin->value);
        $listing = Listing::factory()->pending()->create(['provider_id' => $this->seller->id]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/admin/listings')->assertNotFound();
        $this->getJson("/api/admin/listings/{$listing->id}")->assertNotFound();
        $this->patchJson("/api/admin/listings/{$listing->id}/approve")->assertNotFound();
        $this->patchJson("/api/admin/listings/{$listing->id}/reject", ['reason' => 'x'])->assertNotFound();
        $this->postJson('/api/admin/listings', ['title' => 'x'])->assertNotFound();
        $this->getJson('/api/admin/stats/listings')->assertNotFound();
        $this->getJson('/api/admin/inbox/counts')->assertOk()->assertJsonPath('data.listings_pending', 0);
    }

    public function test_an_order_already_in_progress_can_still_finish(): void
    {
        // The seller still answers a pending order, the buyer pays, both confirm.
        $listing = Listing::factory()->create(['provider_id' => $this->seller->id, 'price' => 50, 'price_unit' => 'per_hour', 'currency' => 'AZN']);
        $booking = Booking::factory()->create([
            'customer_id' => $this->buyer->id,
            'provider_id' => $this->seller->id,
            'listing_id' => $listing->id,
            'category_id' => $listing->category_id,
            'farm_id' => Farm::factory()->create(['user_id' => $this->buyer->id])->id,
            'scheduled_for' => now()->addDays(2),
            'estimated_hours' => 6,
            'quoted_price' => 300,
        ]);

        Sanctum::actingAs($this->seller);
        $this->patchJson("/api/bookings/{$booking->id}/accept")->assertOk();

        Sanctum::actingAs($this->buyer);
        $due = (float) $this->getJson("/api/bookings/{$booking->id}")->assertOk()->json('data.total_due');
        $this->postJson("/api/bookings/{$booking->id}/payments", ['amount' => $due, 'method' => 'card'])
            ->assertCreated()->assertJsonPath('data.status', PaymentStatus::Held->value);
    }

    public function test_the_catalogue_is_not_synced_but_contacts_still_expire(): void
    {
        Artisan::call('schedule:list');
        $schedule = Artisan::output();
        $this->assertStringNotContainsString('tapagro:sync', $schedule);
        $this->assertStringContainsString('tapaz:purge', $schedule);
        $this->assertStringContainsString('tractor-jobs:sweep', $schedule);
    }

    public function test_the_assistant_points_at_tractor_work_not_listings(): void
    {
        Listing::factory()->create(['provider_id' => $this->seller->id, 'title' => 'Karbamid gübrəsi']);
        $prompt = app(AiService::class)->systemPrompt($this->buyer, 'gübrə');

        $this->assertStringContainsString('fermachi:tractor/new', $prompt);
        $this->assertStringNotContainsString('fermachi:listing/', $prompt);
        $this->assertStringNotContainsString('fermachi:discover', $prompt);
        $this->assertStringNotContainsString('Karbamid', $prompt);
        $this->assertStringNotContainsString('marketplace', $prompt);
    }

    public function test_tractor_works_and_categories_stay_public(): void
    {
        $this->getJson('/api/categories')->assertOk();
        $this->getJson('/api/tractor-services')->assertOk();
        $this->assertNotNull(Category::where('slug', 'tractor')->value('id'));
    }
}
