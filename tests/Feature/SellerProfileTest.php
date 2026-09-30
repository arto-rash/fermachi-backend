<?php

namespace Tests\Feature;

use App\Enums\ListingType;
use App\Enums\PriceUnit;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SellerProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $goods;

    private Category $rental;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        $this->user = User::factory()->create();
        $this->user->assignRole(UserRole::Member->value);

        $this->goods = Category::factory()->goods()->create();
        $this->rental = Category::factory()->rental()->create();
    }

    public function test_upsert_creates_the_profile_and_syncs_product_types(): void
    {
        Sanctum::actingAs($this->user);

        $this->putJson('/api/seller-profile', [
            'business_name' => 'AgroTech MMC',
            'voen' => '1234567891',
            'category_ids' => [$this->goods->id],
        ])->assertOk()
            ->assertJsonPath('data.is_seller', true)
            ->assertJsonPath('data.can_sell_goods', true)
            ->assertJsonPath('data.seller_profile.business_name', 'AgroTech MMC')
            ->assertJsonPath('data.seller_profile.has_voen', true);

        $this->assertDatabaseHas('seller_profiles', [
            'user_id' => $this->user->id,
            'business_name' => 'AgroTech MMC',
            'voen' => '1234567891',
        ]);
        $this->assertDatabaseHas('category_seller_profile', [
            'category_id' => $this->goods->id,
        ]);
    }

    public function test_omitting_category_ids_keeps_product_types(): void
    {
        Sanctum::actingAs($this->user);

        $this->putJson('/api/seller-profile', ['business_name' => 'AgroTech', 'category_ids' => [$this->goods->id]])->assertOk();
        // The mobile app edits only the name and VÖEN.
        $this->putJson('/api/seller-profile', ['business_name' => 'AgroTech MMC', 'voen' => '1234567891'])->assertOk();

        $this->assertDatabaseHas('category_seller_profile', ['category_id' => $this->goods->id]);
    }

    public function test_an_explicit_empty_list_clears_product_types(): void
    {
        Sanctum::actingAs($this->user);

        $this->putJson('/api/seller-profile', ['business_name' => 'AgroTech', 'category_ids' => [$this->goods->id]])->assertOk();
        $this->putJson('/api/seller-profile', ['business_name' => 'AgroTech', 'category_ids' => []])->assertOk();

        $this->assertDatabaseMissing('category_seller_profile', ['category_id' => $this->goods->id]);
    }

    public function test_upsert_updates_the_same_row_not_a_second_one(): void
    {
        Sanctum::actingAs($this->user);

        $this->putJson('/api/seller-profile', ['business_name' => 'First'])->assertOk();
        $this->putJson('/api/seller-profile', ['business_name' => 'Renamed'])->assertOk();

        $this->assertSame(1, $this->user->sellerProfile()->count());
        $this->assertDatabaseHas('seller_profiles', ['user_id' => $this->user->id, 'business_name' => 'Renamed']);
    }

    public function test_voen_must_be_ten_digits(): void
    {
        Sanctum::actingAs($this->user);

        $this->putJson('/api/seller-profile', ['business_name' => 'AgroTech', 'voen' => '12345'])
            ->assertStatus(422)->assertJsonValidationErrors('voen');
    }

    public function test_business_name_is_required(): void
    {
        Sanctum::actingAs($this->user);

        $this->putJson('/api/seller-profile', ['voen' => '1234567891'])
            ->assertStatus(422)->assertJsonValidationErrors('business_name');
    }

    public function test_a_goods_listing_is_blocked_without_a_voen(): void
    {
        Sanctum::actingAs($this->user);

        // A seller profile with no VÖEN is not enough to sell goods.
        $this->putJson('/api/seller-profile', ['business_name' => 'AgroTech'])->assertOk();

        $this->postJson('/api/provider/listings', $this->goodsPayload())
            ->assertStatus(422)->assertJsonValidationErrors('voen');
    }

    public function test_a_goods_listing_is_allowed_once_a_voen_exists(): void
    {
        Sanctum::actingAs($this->user);

        $this->putJson('/api/seller-profile', ['business_name' => 'AgroTech', 'voen' => '1234567891'])->assertOk();

        $this->postJson('/api/provider/listings', $this->goodsPayload())->assertCreated();
    }

    public function test_rental_listings_never_need_a_voen(): void
    {
        Sanctum::actingAs($this->user);

        // No seller profile at all: renting out machinery is the farmer path.
        $this->postJson('/api/provider/listings', [
            'category_id' => $this->rental->id,
            'type' => ListingType::Rental->value,
            'title' => 'MTZ Belarus 82',
            'price' => 60,
            'price_unit' => PriceUnit::PerHour->value,
            'currency' => 'AZN',
        ])->assertCreated();
    }

    /** @return array<string, mixed> */
    private function goodsPayload(array $overrides = []): array
    {
        return array_merge([
            'category_id' => $this->goods->id,
            'type' => ListingType::Goods->value,
            'title' => 'Kalium sulfat',
            'price' => 12,
            'price_unit' => PriceUnit::PerKg->value,
            'currency' => 'AZN',
            'quantity_available' => 100,
            'unit' => 'kg',
        ], $overrides);
    }
}
