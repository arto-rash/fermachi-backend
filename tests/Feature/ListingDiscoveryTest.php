<?php

namespace Tests\Feature;

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ListingDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
    }

    public function test_only_available_listings_are_returned(): void
    {
        $provider = User::factory()->create();

        Listing::factory()->create([
            'provider_id' => $provider->id,
            'status' => ListingStatus::Available->value,
        ]);
        Listing::factory()->create([
            'provider_id' => $provider->id,
            'status' => ListingStatus::Maintenance->value,
        ]);

        $this->getJson('/api/listings')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_radius_filter_excludes_far_listings(): void
    {
        $provider = User::factory()->create();

        // Near Baku
        Listing::factory()->create([
            'provider_id' => $provider->id,
            'status' => ListingStatus::Available->value,
            'current_lat' => 40.4093,
            'current_lng' => 49.8671,
        ]);

        // Far away (London)
        Listing::factory()->create([
            'provider_id' => $provider->id,
            'status' => ListingStatus::Available->value,
            'current_lat' => 51.5,
            'current_lng' => -0.12,
        ]);

        $response = $this->getJson('/api/listings?lat=40.4093&lng=49.8671&radius_km=50');

        $response->assertOk();
        $this->assertEquals(1, count($response->json('data')));
    }

    public function test_type_filter_returns_only_that_type(): void
    {
        $provider = User::factory()->create();

        Listing::factory()->create(['provider_id' => $provider->id]); // rental (default)
        Listing::factory()->goods()->create(['provider_id' => $provider->id]);

        $this->getJson('/api/listings?type=goods')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'goods');
    }

    public function test_coordinate_less_goods_survive_a_radius_search(): void
    {
        $provider = User::factory()->create();

        // A located rental inside the radius.
        Listing::factory()->create([
            'provider_id' => $provider->id,
            'current_lat' => 40.4093,
            'current_lng' => 49.8671,
        ]);
        // A located rental far outside the radius (London).
        Listing::factory()->create([
            'provider_id' => $provider->id,
            'current_lat' => 51.5,
            'current_lng' => -0.12,
        ]);
        // Goods carry no coordinates.
        Listing::factory()->goods()->create(['provider_id' => $provider->id]);

        // "Nearby" keeps the in-radius rental and the coordinate-less goods, but
        // still drops the far-away located rental — so goods are never hidden.
        $data = $this->getJson('/api/listings?lat=40.4093&lng=49.8671&radius_km=50')
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $data);
        $types = collect($data)->pluck('type')->sort()->values()->all();
        $this->assertEquals(['goods', 'rental'], $types);
    }
}
