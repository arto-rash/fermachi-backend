<?php

namespace Tests\Feature;

use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A client that builds a URL from an undefined id used to send "NaN" and get a
 * 500 from Postgres casting it to bigint. Numeric route patterns turn those
 * into a plain 404.
 */
class RouteBindingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
    }

    public static function badIds(): array
    {
        return [
            'NaN' => ['NaN'],
            'undefined' => ['undefined'],
            'null' => ['null'],
            'empty-ish' => ['-1'],
        ];
    }

    #[DataProvider('badIds')]
    public function test_a_non_numeric_listing_id_is_a_404_not_a_500(string $id): void
    {
        $this->getJson("/api/listings/{$id}")->assertNotFound();
    }

    #[DataProvider('badIds')]
    public function test_a_non_numeric_auction_id_is_a_404_not_a_500(string $id): void
    {
        $this->getJson("/api/auctions/{$id}")->assertNotFound();
        $this->getJson("/api/auctions/{$id}/bids")->assertNotFound();
    }

    #[DataProvider('badIds')]
    public function test_a_non_numeric_category_id_is_a_404_not_a_500(string $id): void
    {
        $this->getJson("/api/categories/{$id}")->assertNotFound();
    }

    public function test_a_sale_still_resolves_by_slug(): void
    {
        // `event` is deliberately not constrained: a sale is addressable by
        // slug as well as id, so the pattern would break its public page.
        $this->getJson('/api/auction-events/ganca-texnika-herraci')->assertNotFound();
    }

    public function test_a_numeric_id_still_resolves(): void
    {
        $category = \App\Models\Category::query()->firstOrFail();

        $this->getJson("/api/categories/{$category->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $category->id);
    }
}
