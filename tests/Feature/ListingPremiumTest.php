<?php

namespace Tests\Feature;

use App\Enums\PaymentStatus;
use App\Models\Listing;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ListingPremiumTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
    }

    public function test_owner_can_make_a_listing_premium_and_is_charged(): void
    {
        $owner = User::factory()->create();
        $listing = Listing::factory()->create(['provider_id' => $owner->id]);

        Sanctum::actingAs($owner);
        $this->postJson("/api/provider/listings/{$listing->id}/premium")
            ->assertOk()
            ->assertJsonPath('data.is_premium', true);

        $listing->refresh();
        $this->assertNotNull($listing->premium_until);
        $this->assertTrue($listing->premium_until->isFuture());

        $payment = Payment::query()->first();
        $this->assertNotNull($payment);
        $this->assertNull($payment->booking_id);
        $this->assertSame($owner->id, $payment->payer_id);
        $this->assertSame(PaymentStatus::Completed, $payment->status);
        $this->assertEqualsWithDelta(5.0, (float) $payment->amount, 0.001);
        $this->assertSame('listing_premium', $payment->metadata['purpose']);
    }

    public function test_non_owner_cannot_make_a_listing_premium(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $listing = Listing::factory()->create(['provider_id' => $owner->id]);

        Sanctum::actingAs($stranger);
        $this->postJson("/api/provider/listings/{$listing->id}/premium")->assertForbidden();

        $this->assertNull($listing->fresh()->premium_until);
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_buying_again_stacks_another_month(): void
    {
        $owner = User::factory()->create();
        $listing = Listing::factory()->create([
            'provider_id' => $owner->id,
            'premium_until' => now()->addDays(10),
        ]);

        Sanctum::actingAs($owner);
        $this->postJson("/api/provider/listings/{$listing->id}/premium")->assertOk();

        // ~10 remaining + 30 bought = well past 35 days out.
        $this->assertTrue($listing->fresh()->premium_until->greaterThan(now()->addDays(35)));
    }

    public function test_premium_listings_are_returned_first(): void
    {
        $owner = User::factory()->create();

        // The premium listing is created FIRST, so plain "newest first" ordering
        // would otherwise bury it under the normal one.
        Listing::factory()->create([
            'provider_id' => $owner->id,
            'title' => 'Premium one',
            'premium_until' => now()->addDays(5),
        ]);
        Listing::factory()->create([
            'provider_id' => $owner->id,
            'title' => 'Normal newer',
        ]);

        $this->getJson('/api/listings')
            ->assertOk()
            ->assertJsonPath('data.0.title', 'Premium one');
    }
}
