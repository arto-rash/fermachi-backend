<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OpenRequestFlowTest extends TestCase
{
    use RefreshDatabase;

    protected User $customer;

    protected User $provider;

    protected Category $tractor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->customer = User::factory()->create(['home_lat' => 40.40, 'home_lng' => 49.86]);
        $this->customer->assignRole(UserRole::Member->value);

        $this->provider = User::factory()->create(['home_lat' => 40.41, 'home_lng' => 49.87]);
        $this->provider->assignRole(UserRole::Member->value);

        $this->tractor = Category::where('slug', 'tractor')->firstOrFail();

        // The provider has an available tractor listing near the request location,
        // which is how they become a notification candidate.
        Listing::factory()->create([
            'provider_id' => $this->provider->id,
            'category_id' => $this->tractor->id,
            'current_lat' => 40.41,
            'current_lng' => 49.87,
        ]);
    }

    public function test_customer_posts_open_request_and_provider_is_notified(): void
    {
        Sanctum::actingAs($this->customer);

        $res = $this->postJson('/api/bookings', [
            'category_id' => $this->tractor->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'location_lat' => 40.40,
            'location_lng' => 49.86,
            'estimated_hectares' => 6,
            'notes' => 'Need a tractor for plowing next week.',
        ])->assertCreated();

        $res->assertJsonPath('data.is_open', true);
        $this->assertNull($res->json('data.provider'));

        // The nearby provider received a "request nearby" notification.
        $this->assertEquals(1, $this->provider->fresh()->notifications()->count());
    }

    public function test_provider_can_discover_and_claim_then_customer_is_notified(): void
    {
        Sanctum::actingAs($this->customer);
        $bookingId = $this->postJson('/api/bookings', [
            'category_id' => $this->tractor->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'location_lat' => 40.40,
            'location_lng' => 49.86,
        ])->json('data.id');

        // Provider sees it in the nearby-requests feed.
        Sanctum::actingAs($this->provider);
        $this->getJson('/api/requests/open?lat=40.40&lng=49.86&radius_km=50')
            ->assertOk()
            ->assertJsonPath('data.0.id', $bookingId);

        // Provider claims it.
        $claim = $this->patchJson("/api/bookings/$bookingId/claim")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value)
            ->assertJsonPath('data.provider.id', $this->provider->id);

        // A single user-pair conversation now backs the chat, with both parties.
        $conversationId = $claim->json('data.conversation_id');
        $this->assertNotNull($conversationId);
        $this->assertDatabaseHas('conversation_participants', [
            'conversation_id' => $conversationId, 'user_id' => $this->customer->id,
        ]);
        $this->assertDatabaseHas('conversation_participants', [
            'conversation_id' => $conversationId, 'user_id' => $this->provider->id,
        ]);

        // The customer was notified that their request was accepted.
        $this->assertEquals(1, $this->customer->fresh()->notifications()->count());
    }

    public function test_two_bookings_between_the_same_users_share_one_conversation(): void
    {
        // Customer posts two separate open requests.
        Sanctum::actingAs($this->customer);
        $first = $this->postJson('/api/bookings', [
            'category_id' => $this->tractor->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'location_lat' => 40.40, 'location_lng' => 49.86,
        ])->json('data.id');
        $second = $this->postJson('/api/bookings', [
            'category_id' => $this->tractor->id,
            'scheduled_for' => now()->addDays(3)->toIso8601String(),
            'location_lat' => 40.40, 'location_lng' => 49.86,
        ])->json('data.id');

        // Provider claims both; they must land in the same per-user-pair thread.
        Sanctum::actingAs($this->provider);
        $c1 = $this->patchJson("/api/bookings/$first/claim")->assertOk()->json('data.conversation_id');
        $c2 = $this->patchJson("/api/bookings/$second/claim")->assertOk()->json('data.conversation_id');

        $this->assertNotNull($c1);
        $this->assertSame($c1, $c2, 'Bookings between the same two users should share one conversation.');
    }

    public function test_claim_with_price_starts_negotiation_and_customer_agrees(): void
    {
        Sanctum::actingAs($this->customer);
        $bookingId = $this->postJson('/api/bookings', [
            'category_id' => $this->tractor->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'location_lat' => 40.40,
            'location_lng' => 49.86,
        ])->json('data.id');

        // Provider claims with an opening price proposal.
        Sanctum::actingAs($this->provider);
        $claim = $this->patchJson("/api/bookings/$bookingId/claim", ['quoted_price' => 450])
            ->assertOk()
            ->assertJsonPath('data.quoted_price', 450);
        $this->assertNull($claim->json('data.agreed_price'));

        // No agreed price yet — the job cannot start.
        $this->patchJson("/api/bookings/$bookingId/start")->assertForbidden();

        // Customer agrees, then funds escrow (459: 450 base + 2% buyer fee); the
        // provider can start once it's funded and the time window opens.
        Sanctum::actingAs($this->customer);
        $this->patchJson("/api/bookings/$bookingId/agree-price")
            ->assertOk()
            ->assertJsonPath('data.agreed_price', 450);
        $this->postJson("/api/bookings/$bookingId/payments", ['amount' => 459, 'method' => 'cash'])->assertCreated();

        Sanctum::actingAs($this->provider);
        $this->travelTo(now()->addDays(2)->subHour());
        $this->patchJson("/api/bookings/$bookingId/start")->assertOk();
    }

    public function test_customer_cannot_claim_their_own_request(): void
    {
        Sanctum::actingAs($this->customer);
        $bookingId = $this->postJson('/api/bookings', [
            'category_id' => $this->tractor->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'location_lat' => 40.40,
            'location_lng' => 49.86,
        ])->json('data.id');

        $this->patchJson("/api/bookings/$bookingId/claim")->assertForbidden();
    }

    public function test_open_request_requires_category_or_listing(): void
    {
        Sanctum::actingAs($this->customer);
        $this->postJson('/api/bookings', [
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'location_lat' => 40.40,
            'location_lng' => 49.86,
        ])->assertStatus(422)->assertJsonValidationErrors(['listing_id']);
    }
}
