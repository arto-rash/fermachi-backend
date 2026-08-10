<?php

namespace Tests\Feature;

use App\Enums\ListingSource;
use App\Enums\ListingStatus;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Services\Tapagro\TapagroClient;
use App\Services\Tapagro\TapagroMapper;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Imported partner listings (tapagro.az) are referral-only. They must be
 * discoverable and look like any other card, but every path that would
 * transact against one has to refuse.
 */
class ExternalListingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
    }

    public function test_external_listings_are_publicly_discoverable(): void
    {
        $listing = Listing::factory()->goods()->external()->create(['title' => 'Ammonium nitrat']);

        $this->getJson('/api/listings')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $listing->id)
            ->assertJsonPath('data.0.is_external', true)
            ->assertJsonPath('data.0.source', 'tapagro')
            ->assertJsonPath('data.0.external_url', $listing->external_url)
            ->assertJsonPath('data.0.external_store_name', $listing->external_store_name)
            // No Fermachi seller stands behind an imported row.
            ->assertJsonPath('data.0.provider', null);
    }

    public function test_our_own_listings_always_outrank_imported_ones(): void
    {
        // Created first, so "newest first" alone would put the partner row on top.
        $external = Listing::factory()->goods()->external()->create();
        $native = Listing::factory()->goods()->create(['provider_id' => User::factory()]);

        $ids = $this->getJson('/api/listings')->assertOk()->json('data.*.id');

        $this->assertSame([$native->id, $external->id], $ids);
    }

    public function test_premium_partner_listing_still_ranks_below_our_own(): void
    {
        // Premium is the one thing that floats a listing to the top. An imported
        // row can't buy it, but if one ever carried the flag it must not jump us.
        $external = Listing::factory()->goods()->external()->create(['premium_until' => now()->addMonth()]);
        $native = Listing::factory()->goods()->create(['provider_id' => User::factory()]);

        $ids = $this->getJson('/api/listings')->assertOk()->json('data.*.id');

        $this->assertSame([$native->id, $external->id], $ids);
    }

    public function test_an_external_listing_cannot_be_ordered(): void
    {
        $buyer = User::factory()->create(['phone_verified_at' => now()]);
        $listing = Listing::factory()->goods()->external()->create();

        $this->actingAs($buyer)
            ->postJson('/api/bookings', [
                'listing_id' => $listing->id,
                'quantity' => 2,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('listing_id');

        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_nobody_can_edit_or_delete_an_external_listing(): void
    {
        $listing = Listing::factory()->goods()->external()->create();
        $member = User::factory()->create(['phone_verified_at' => now()]);
        $admin = User::factory()->create(['phone_verified_at' => now()]);
        $admin->assignRole('admin');

        // Even an admin: the importer owns the row and would overwrite the edit.
        foreach ([$member, $admin] as $user) {
            $this->assertFalse($user->can('update', $listing));
            $this->assertFalse($user->can('delete', $listing));
        }
    }

    public function test_an_external_listing_cannot_be_promoted_to_premium(): void
    {
        $admin = User::factory()->create(['phone_verified_at' => now()]);
        $admin->assignRole('admin');
        $listing = Listing::factory()->goods()->external()->create();

        $this->actingAs($admin)
            ->postJson("/api/provider/listings/{$listing->id}/premium")
            ->assertForbidden();

        $this->assertNull($listing->fresh()->premium_until);
    }

    public function test_external_listings_stay_out_of_the_admin_queue_and_stats(): void
    {
        $admin = User::factory()->create(['phone_verified_at' => now()]);
        $admin->assignRole('admin');
        $native = Listing::factory()->goods()->create(['provider_id' => User::factory()]);
        Listing::factory()->goods()->external()->count(3)->create();

        $this->actingAs($admin)
            ->getJson('/api/admin/listings?status=all')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $native->id);

        $this->actingAs($admin)
            ->getJson('/api/admin/stats')
            ->assertOk()
            ->assertJsonPath('listings.total', 1)
            ->assertJsonPath('listings.external', 3);
    }

    public function test_a_provider_never_sees_partner_rows_among_their_own(): void
    {
        $provider = User::factory()->create(['phone_verified_at' => now()]);
        Listing::factory()->goods()->create(['provider_id' => $provider->id]);
        Listing::factory()->goods()->external()->create();

        $this->actingAs($provider)
            ->getJson('/api/provider/listings')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    // ---- importer ----

    public function test_the_importer_maps_a_product_onto_our_taxonomy(): void
    {
        $this->seed(TaxonomySeeder::class);

        $listing = $this->mapper()->mapProduct([
            'id' => 79167,
            'name' => 'Medeya, ME / 1 litr',
            'storeName' => 'OLİMP AGRO MMC',
            'price' => ['initialPrice' => 32, 'discount' => 0, 'discountedPrice' => 32],
            'thumbnailPath' => 'public/files/products/79167/thumbnail',
            'thumbnailName' => 'IMG_5852.jpeg',
            'measurementUnitName' => 'litr',
            'description' => '<p>Medeya 1lt</p>',
            'productType' => ['id' => 161, 'name' => 'Bütün pestisidlər'],
            'subcategory' => ['id' => 3, 'name' => 'Pestisidlər'],
        ]);

        $this->assertNotNull($listing);
        $this->assertSame('tapagro', $listing['source']);
        $this->assertSame('79167', $listing['external_id']);
        $this->assertSame('https://tapagro.az/mehsullar/mehsul-etraflisi/79167', $listing['external_url']);
        $this->assertSame('goods', $listing['type']);
        $this->assertSame(32.0, $listing['price']);
        $this->assertSame('litr', $listing['unit']);
        // "litr" has no PriceUnit case; the raw unit carries it instead of us
        // inventing one.
        $this->assertNull($listing['price_unit']);
        // Remote HTML is flattened, never stored as markup.
        $this->assertSame('Medeya 1lt', $listing['description']);
        $this->assertSame(
            Category::where('slug', 'plant-protection')->value('id'),
            $listing['category_id'],
        );
    }

    public function test_product_type_resolves_a_finer_category_than_the_category_alone(): void
    {
        $this->seed(TaxonomySeeder::class);

        $listing = $this->mapper()->mapProduct([
            'id' => 1012,
            'name' => 'Ammonium Nitrat / 1.00 kq',
            'price' => ['discountedPrice' => 0.53],
            'measurementUnitName' => 'kq',
            'productType' => ['id' => 401, 'name' => 'Ammonium nitrat'],
            'subcategory' => ['id' => 1, 'name' => 'Gübrələr'],
        ]);

        $this->assertSame(
            Category::where('slug', 'fertilizer-ammonium-nitrate')->value('id'),
            $listing['category_id'],
        );
        $this->assertSame('per_kg', $listing['price_unit']);
    }

    public function test_a_product_without_an_image_gets_no_photo_url(): void
    {
        // Their thumbnail route answers HTTP 500 rather than 404 when a product
        // has no image, so emitting the URL anyway would show a broken card.
        $listing = $this->mapper()->mapProduct([
            'id' => 1012,
            'name' => 'Ammonium Nitrat',
            'price' => ['discountedPrice' => 0.53],
            'thumbnailPath' => 'public/files/products/1012/thumbnail',
            'thumbnailName' => null,
            'productType' => ['id' => 160],
            'subcategory' => ['id' => 1, 'name' => 'Gübrələr'],
        ]);

        $this->assertNull($listing['photo_url']);
        $this->assertSame([], $listing['photos']);
    }

    public function test_a_negotiable_price_becomes_null_rather_than_zero(): void
    {
        $listing = $this->mapper()->mapProduct([
            'id' => 24215,
            'name' => 'Vigorroot 6-30-0',
            'bargainMethod' => ['label' => 'AGREEMENT'],
            'price' => ['initialPrice' => null, 'discount' => 0, 'discountedPrice' => null],
            'productType' => ['id' => 160],
            'subcategory' => ['id' => 1, 'name' => 'Gübrələr'],
        ]);

        $this->assertNull($listing['price']);
    }

    public function test_an_unmappable_category_is_skipped_not_guessed(): void
    {
        $listing = $this->mapper()->mapProduct([
            'id' => 999,
            'name' => 'Torpaq sahəsi',
            'productType' => ['id' => 1],
            'subcategory' => ['id' => 77, 'name' => 'Torpaq və obyekt'],
        ]);

        $this->assertNull($listing);
    }

    public function test_sync_upserts_idempotently_and_hides_vanished_products(): void
    {
        $this->seed(TaxonomySeeder::class);

        // One stub reading a mutable list: Http::fake() APPENDS stubs rather
        // than replacing them, so re-faking mid-test would keep serving the
        // first response.
        $catalogue = [$this->fakeProduct(1, 'Karbamid 1'), $this->fakeProduct(2, 'Karbamid 2')];
        $this->fakeCatalogue($catalogue);

        $this->artisan('tapagro:sync')->assertSuccessful();
        $this->assertSame(2, Listing::query()->external()->count());

        // Second run over the same feed must not duplicate anything.
        $this->artisan('tapagro:sync')->assertSuccessful();
        $this->assertSame(2, Listing::query()->external()->count());

        // Product 2 disappears upstream: hidden, not deleted, so its id and any
        // link to it survive a bad day on their side.
        $catalogue = [$this->fakeProduct(1, 'Karbamid 1')];

        $this->artisan('tapagro:sync')->assertSuccessful();

        $this->assertSame(2, Listing::query()->external()->count());
        $this->assertSame(
            ListingStatus::Inactive,
            Listing::query()->where('external_id', '2')->sole()->status,
        );
        // And it drops out of discovery, which only returns available listings.
        $this->getJson('/api/listings')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_sync_writes_nothing_on_a_dry_run(): void
    {
        $catalogue = [$this->fakeProduct(1, 'Karbamid')];
        $this->fakeCatalogue($catalogue);

        $this->artisan('tapagro:sync --dry-run')->assertSuccessful();

        $this->assertSame(0, Listing::query()->external()->count());
    }

    public function test_a_mid_run_outage_never_hides_the_existing_catalogue(): void
    {
        $this->seed(TaxonomySeeder::class);

        $catalogue = [$this->fakeProduct(1, 'Karbamid 1'), $this->fakeProduct(2, 'Karbamid 2')];
        $this->fakeCatalogue($catalogue);
        $this->artisan('tapagro:sync')->assertSuccessful();
        $this->assertSame(2, Listing::query()->external()->available()->count());

        // Their API goes down mid-run. Nothing was withdrawn upstream, so
        // nothing may be hidden: a failed run must leave the catalogue intact
        // rather than read an empty feed as "everything is gone".
        $catalogue = null;

        $this->artisan('tapagro:sync')->assertFailed();

        $this->assertSame(2, Listing::query()->external()->available()->count());
        $this->getJson('/api/listings')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_requests_go_direct_when_no_proxy_is_configured(): void
    {
        config()->set('marketplace.tapagro.proxy', null);

        $this->assertArrayNotHasKey('proxy', $this->clientOptions());
    }

    public function test_requests_route_through_the_proxy_when_one_is_configured(): void
    {
        // Tapagro refuses some hosting ranges outright, so the sync has to be
        // routable through a host they answer.
        config()->set('marketplace.tapagro.proxy', 'http://user:pass@proxy.example:3128');

        $this->assertSame('http://user:pass@proxy.example:3128', $this->clientOptions()['proxy'] ?? null);
    }

    public function test_check_reports_reachability_without_writing_anything(): void
    {
        $catalogue = [$this->fakeProduct(1, 'Karbamid')];
        $this->fakeCatalogue($catalogue);

        $this->artisan('tapagro:sync --check')->assertSuccessful();
        $this->assertSame(0, Listing::query()->external()->count());

        // And it fails loudly when they can't be reached, so a blocked host is
        // found by running one command rather than by a silent 03:00 run.
        $catalogue = null;
        $this->artisan('tapagro:sync --check')->assertFailed();
    }

    /**
     * The Guzzle options the client would send, without touching the network.
     *
     * @return array<string, mixed>
     */
    private function clientOptions(): array
    {
        $client = app(TapagroClient::class);

        return (new class($client) extends TapagroClient
        {
            public function __construct(private readonly TapagroClient $inner)
            {
                //
            }

            public function optionsFor(): array
            {
                $http = (fn () => $this->http())->call($this->inner);

                return $http->getOptions();
            }
        })->optionsFor();
    }

    public function test_sync_is_a_no_op_when_disabled(): void
    {
        config()->set('marketplace.tapagro.enabled', false);
        Http::fake();

        $this->artisan('tapagro:sync')->assertSuccessful();

        Http::assertNothingSent();
    }

    /**
     * Serve `$products` (by reference, so a test can change the catalogue
     * between runs) from the product feed, and an empty farmer feed. Set
     * `$products` to null to simulate their API being down.
     *
     * One stub reading a mutable list, because Http::fake() APPENDS stubs
     * rather than replacing them: re-faking mid-test would keep serving the
     * first response.
     *
     * @param  array<int, array<string, mixed>>|null  $products
     */
    private function fakeCatalogue(?array &$products): void
    {
        // Don't actually sleep through the importer's retry backoff.
        config()->set('marketplace.tapagro.retry_waits', [0, 0]);

        Http::fake(function ($request) use (&$products) {
            if ($products === null) {
                return Http::response('gateway down', 502);
            }

            if (str_contains($request->url(), '/farmer-products')) {
                return Http::response(['content' => [], 'totalPages' => 1, 'totalElements' => 0]);
            }

            return Http::response([
                'content' => $products,
                'totalPages' => 1,
                'totalElements' => count($products),
            ]);
        });
    }

    /** @return array<string, mixed> */
    private function fakeProduct(int $id, string $name): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'storeName' => 'Test MMC',
            'price' => ['initialPrice' => 10, 'discount' => 0, 'discountedPrice' => 10],
            'thumbnailPath' => "public/files/products/{$id}/thumbnail",
            'thumbnailName' => 'x.jpg',
            'measurementUnitName' => 'kq',
            'productType' => ['id' => 402, 'name' => 'Karbamid'],
            'subcategory' => ['id' => 1, 'name' => 'Gübrələr'],
        ];
    }

    private function mapper(): TapagroMapper
    {
        return new TapagroMapper(app(TapagroClient::class));
    }
}
