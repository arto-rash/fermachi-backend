<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Auction;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SIMA, Azerbaijan's mobile e-signature. Signing up and browsing need only a
 * phone; bidding needs a legally recognised identity, because a bid commits
 * real money on a machine.
 */
class SimaVerificationTest extends TestCase
{
    use RefreshDatabase;

    protected User $member;

    protected Auction $auction;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->member = User::factory()->simaUnverified()->create();
        $this->member->assignRole(UserRole::Member->value);

        $seller = User::factory()->create();
        $seller->assignRole(UserRole::Member->value);
        $listing = Listing::factory()->auction()->create(['provider_id' => $seller->id]);
        $this->auction = Auction::factory()->withBuyNow(4000)->create([
            'listing_id' => $listing->id,
            'seller_id' => $seller->id,
            'starting_price' => 500,
        ]);
    }

    public function test_signing_up_and_browsing_need_no_sima(): void
    {
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        Sanctum::actingAs($this->member);

        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.sima_verified', false);
        $this->getJson('/api/auctions')->assertOk();
        $this->getJson("/api/auctions/{$this->auction->id}")
            ->assertOk()
            // The client is told to prompt rather than offer a bid box.
            ->assertJsonPath('data.needs_sima', true)
            ->assertJsonPath('data.can_bid', false);
    }

    public function test_bidding_is_refused_until_the_identity_is_proven(): void
    {
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        Sanctum::actingAs($this->member);

        $this->postJson("/api/auctions/{$this->auction->id}/bids", ['max_amount' => 600])
            ->assertForbidden();
        $this->postJson("/api/auctions/{$this->auction->id}/buy-now")
            ->assertForbidden();
    }

    public function test_a_member_confirms_in_the_sima_app_and_can_then_bid(): void
    {
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        Sanctum::actingAs($this->member);

        $start = $this->postJson('/api/auth/sima/start')->assertOk();
        $reference = $start->json('reference');
        $this->assertNotEmpty($reference);
        $this->assertNotEmpty($start->json('code'));
        $this->assertNotEmpty($start->json('expires_at'));

        $this->postJson('/api/auth/sima/confirm', ['reference' => $reference])
            ->assertOk()
            ->assertJsonPath('data.sima_verified', true);

        $this->assertNotNull($this->member->fresh()->sima_verified_at);

        $this->postJson("/api/auctions/{$this->auction->id}/bids", ['max_amount' => 600])
            ->assertOk()
            ->assertJsonPath('data.current_price', 500);
    }

    public function test_an_unknown_confirmation_is_refused(): void
    {
        Sanctum::actingAs($this->member);

        $this->postJson('/api/auth/sima/confirm', ['reference' => 'sima_nonsense'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'sima_failed');

        $this->assertNull($this->member->fresh()->sima_verified_at);
    }

    public function test_a_confirmation_cannot_be_replayed_or_reused_by_someone_else(): void
    {
        Sanctum::actingAs($this->member);
        $reference = $this->postJson('/api/auth/sima/start')->json('reference');

        // Another member cannot claim this confirmation as their own.
        $other = User::factory()->simaUnverified()->create();
        $other->assignRole(UserRole::Member->value);
        Sanctum::actingAs($other);
        $this->postJson('/api/auth/sima/confirm', ['reference' => $reference])->assertStatus(422);

        Sanctum::actingAs($this->member);
        $this->postJson('/api/auth/sima/confirm', ['reference' => $reference])->assertOk();
        // Spent: a replay of the same challenge proves nothing.
        $this->member->forceFill(['sima_verified_at' => null])->save();
        $this->postJson('/api/auth/sima/confirm', ['reference' => $reference])->assertStatus(422);
    }

    public function test_starting_again_when_already_verified_just_says_so(): void
    {
        $this->member->forceFill(['sima_verified_at' => now()])->save();
        Sanctum::actingAs($this->member);

        $this->postJson('/api/auth/sima/start')->assertOk()->assertJsonPath('verified', true);
    }
}
