<?php

namespace Tests\Feature;

use App\Enums\ListingType;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** A listing names the city or district it is in (config/cities.php). */
class ListingCityTest extends TestCase
{
    use RefreshDatabase;

    protected User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        Notification::fake();
        $this->seller = User::factory()->create();
    }

    private function rental(array $overrides = []): array
    {
        return $overrides + [
            'category_id' => Category::query()->where('type', ListingType::Rental->value)->firstOrFail()->id,
            'type' => ListingType::Rental->value,
            'title' => 'MTZ 82',
            'price' => 50,
            'price_unit' => 'per_hour',
        ];
    }

    public function test_the_city_list_is_public_and_localized(): void
    {
        $res = $this->getJson('/api/cities')->assertOk();

        $ganja = collect($res->json('data'))->firstWhere('slug', 'ganja');
        $this->assertSame(['az' => 'Gəncə', 'en' => 'Ganja', 'ru' => 'Гянджа'], $ganja['name']);
        $this->assertEqualsWithDelta(40.68, $ganja['lat'], 0.01);
    }

    public function test_naming_a_city_pins_a_rental_at_the_town_centre(): void
    {
        Sanctum::actingAs($this->seller);

        $this->withHeader('X-Locale', 'en')
            ->postJson('/api/provider/listings', $this->rental(['city' => 'shaki']))
            ->assertCreated()
            ->assertJsonPath('data.location.city', 'shaki')
            ->assertJsonPath('data.location.city_name', 'Shaki')
            ->assertJsonPath('data.location.lat', 41.1919);
    }

    public function test_an_exact_point_is_kept_and_its_city_inferred(): void
    {
        Sanctum::actingAs($this->seller);

        // A field a few km outside Gəncə.
        $this->postJson('/api/provider/listings', $this->rental(['current_lat' => 40.70, 'current_lng' => 46.40]))
            ->assertCreated()
            ->assertJsonPath('data.location.city', 'ganja')
            ->assertJsonPath('data.location.lat', 40.7);
    }

    public function test_changing_the_city_moves_the_pin(): void
    {
        $listing = Listing::factory()->create([
            'provider_id' => $this->seller->id,
            'type' => ListingType::Rental->value,
            'current_lat' => null,
            'current_lng' => null,
            'city' => 'baku',
        ]);
        $this->assertEqualsWithDelta(40.41, (float) $listing->current_lat, 0.01);

        Sanctum::actingAs($this->seller);
        $this->putJson("/api/provider/listings/{$listing->id}", $this->rental([
            'category_id' => $listing->category_id,
            'city' => 'lankaran',
        ]))->assertOk()->assertJsonPath('data.location.city', 'lankaran');

        $this->assertEqualsWithDelta(38.75, (float) $listing->fresh()->current_lat, 0.01);
        $this->assertSame('pending', $listing->fresh()->approval_status->value);
    }

    public function test_goods_keep_their_city_without_a_pin(): void
    {
        $listing = Listing::factory()->create([
            'provider_id' => $this->seller->id,
            'type' => ListingType::Goods->value,
            'current_lat' => null,
            'current_lng' => null,
            'city' => 'guba',
        ]);

        $this->assertSame('guba', $listing->city);
        $this->assertNull($listing->current_lat);
    }

    public function test_an_unknown_city_is_rejected(): void
    {
        Sanctum::actingAs($this->seller);

        $this->postJson('/api/provider/listings', $this->rental(['city' => 'atlantis']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('city');
    }

    public function test_discovery_filters_by_city(): void
    {
        foreach (['ganja', 'ganja', 'baku'] as $city) {
            Listing::factory()->create(['provider_id' => $this->seller->id, 'city' => $city]);
        }

        $this->getJson('/api/listings?city=ganja')
            ->assertOk()
            ->assertJsonCount(2, 'data');
    }
}
