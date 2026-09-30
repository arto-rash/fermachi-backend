<?php

namespace Tests\Feature;

use App\Enums\ListingSource;
use App\Enums\ListingStatus;
use App\Models\Category;
use App\Models\Listing;
use App\Models\PartnerStore;
use App\Models\User;
use App\Services\Tapagro\PhoneNormaliser;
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
        // `unit` carries what the price buys; a PriceUnit alongside it would
        // render a second, coarser "per kg" next to the same number.
        $this->assertSame('kq', $listing['unit']);
        $this->assertNull($listing['price_unit']);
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

    /**
     * Fermachi does not carry live animals. The categories are simply absent from
     * the map, so the existing skip-the-unmapped rule keeps them out.
     *
     * @return list<array{int, string}>
     */
    public static function livestockCategories(): array
    {
        return [
            'heyvanlar' => [64, 'Damazlıq düyələr'],
            'qaramal' => [54, 'Simmental buzov'],
            'qoyun' => [55, 'Damazlıq qoyun'],
            'digər heyvan' => [73, 'Damazlıq keçi'],
        ];
    }

    /** @dataProvider livestockCategories */
    public function test_live_animals_are_never_imported(int $categoryId, string $name): void
    {
        $this->seed(TaxonomySeeder::class);

        $this->assertNull($this->mapper()->mapProduct([
            'id' => 4200 + $categoryId,
            'name' => $name,
            'productType' => ['id' => 1],
            'subcategory' => ['id' => $categoryId, 'name' => 'Damazlıq heyvanlar'],
        ]));
    }

    public function test_animal_products_and_feed_are_still_imported(): void
    {
        $this->seed(TaxonomySeeder::class);

        $listing = $this->mapper()->mapProduct([
            'id' => 4300,
            'name' => 'Yem qarışığı, 25 kq',
            'productType' => ['id' => 1],
            'subcategory' => ['id' => 83, 'name' => 'Yem'],
        ]);

        $this->assertNotNull($listing);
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

    public function test_both_feeds_can_share_one_write_batch(): void
    {
        $this->seed(TaxonomySeeder::class);

        // The two feeds don't produce identical rows - a farmer product has no
        // store - and they meet in the products feed's final partial batch. A
        // multi-row upsert is one INSERT, so mismatched columns there failed
        // with "VALUES lists must all be the same length" against 17.7k rows
        // while every smaller run passed.
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/farmer-products')) {
                return Http::response([
                    'content' => [[
                        'id' => 5001,
                        'name' => 'Bal',
                        'fullName' => 'Arı Baba',
                        'price' => 30,
                        'productType' => ['id' => 210],
                        'subcategory' => ['id' => 19],
                    ]],
                    'totalPages' => 1,
                    'totalElements' => 1,
                ]);
            }

            return Http::response([
                'content' => [$this->fakeProduct(1, 'Karbamid')],
                'totalPages' => 1,
                'totalElements' => 1,
            ]);
        });

        $this->artisan('tapagro:sync')->assertSuccessful();

        $this->assertSame(2, Listing::query()->external()->count());
        $this->assertSame(
            '2100',
            Listing::query()->where('external_id', '1')->value('external_store_id'),
        );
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

    /**
     * Their "name" is a slash-joined record, not a title. Rendered whole it
     * wraps to four lines on a card and buries the product.
     *
     * @dataProvider tapagroNames
     */
    public function test_a_product_name_is_split_into_its_parts(
        string $raw,
        string $title,
        ?string $country,
        ?string $brand,
        ?string $unit,
        ?float $amount,
    ): void {
        $parsed = $this->mapper()->parseName($raw);

        $this->assertSame($title, $parsed['title']);
        $this->assertSame($country, $parsed['country']);
        $this->assertSame($brand, $parsed['brand']);
        $this->assertSame($unit, $parsed['unit']);
        $this->assertSame($amount, $parsed['amount']);
    }

    /** @return array<string, array{0:string,1:string,2:?string,3:?string,4:?string,5:?float}> */
    public static function tapagroNames(): array
    {
        return [
            'name / country / unit / qty' => [
                'Nitroammofoska / RUSİYA FEDERASİYASI / kq / 1.00 kq',
                'Nitroammofoska', 'RUSİYA FEDERASİYASI', null, 'kq', 1.0,
            ],
            'name / country / brand / unit / qty' => [
                'Avirmec EC / TÜRKİYƏ / KORUMA KLOR ALKALI / litr / 0.25 litr',
                'Avirmec EC', 'TÜRKİYƏ', 'KORUMA KLOR ALKALI', 'litr', 0.25,
            ],
            'no bare-unit echo' => [
                'Medeya, ME (Медея, МЭ) / 1 litr',
                'Medeya, ME (Медея, МЭ)', null, null, 'litr', 1.0,
            ],
            'brand that is not a country stays as brand' => [
                'Biocal / TÜRKİYƏ / Bioglobal / kq / 1.00 kq',
                'Biocal', 'TÜRKİYƏ', 'Bioglobal', 'kq', 1.0,
            ],
            'no quantity at all' => [
                'Traktor / ALTAY', 'Traktor', null, 'ALTAY', null, null,
            ],
            'a plain name passes through' => [
                'AFKO pivot irrigation systems',
                'AFKO pivot irrigation systems', null, null, null, null,
            ],
            // Must NOT be read as "26 L" of something: it is a model number.
            'model numbers are not quantities' => [
                'IF-14MA-13WF-3 26 L', 'IF-14MA-13WF-3 26 L', null, null, null, null,
            ],
            // A third of their names hyphenate the maker on instead of slashing it.
            'maker appended with a quote' => [
                'Bakir Gold 50 WP-“Modern İnsecticides Ltd”-Hindistan',
                'Bakir Gold 50 WP', null, '“Modern İnsecticides Ltd”-Hindistan', null, null,
            ],
            'maker appended after a spaced dash' => [
                'Nitroammofoska 16-16-16 - "Nevimomsk Azot"',
                'Nitroammofoska 16-16-16', null, '"Nevimomsk Azot"', null, null,
            ],
            'maker appended straight onto a country' => [
                'Fertilex Boron-Türkiyə Republikası / litr / 1 litr',
                'Fertilex Boron', null, 'Türkiyə Republikası', 'litr', 1.0,
            ],
            // The dash rules must not eat real product codes.
            'a hyphenated grade survives' => [
                'Tarımıx 18-18-18 +TE', 'Tarımıx 18-18-18 +TE', null, null, null, null,
            ],
            'a hyphenated model survives' => [
                'Nitro Blue-X', 'Nitro Blue-X', null, null, null, null,
            ],
            // NPK grades use the same separator as the record itself.
            'a bracketed grade is not split' => [
                'Ormiladrip (20/20/20) / kq / 1 kq',
                'Ormiladrip (20/20/20)', null, null, 'kq', 1.0,
            ],
        ];
    }

    public function test_the_price_unit_reflects_what_the_price_actually_buys(): void
    {
        $this->seed(TaxonomySeeder::class);

        // A 0.25 litre bottle: saying "per litr" would misprice it fourfold.
        $pack = $this->mapper()->mapProduct([
            'id' => 5, 'name' => 'Avirmec EC / TÜRKİYƏ / KORUMA KLOR ALKALI / litr / 0.25 litr',
            'price' => ['discountedPrice' => 5],
            'productType' => ['id' => 161], 'subcategory' => ['id' => 3],
        ]);
        $this->assertSame('Avirmec EC', $pack['title']);
        $this->assertSame('0.25 litr', $pack['unit']);
        $this->assertNull($pack['price_unit']);
        $this->assertSame('TÜRKİYƏ', $pack['attributes']['production_country']);
        $this->assertSame('KORUMA KLOR ALKALI', $pack['attributes']['brand']);

        // Priced per single unit: no redundant "1".
        $single = $this->mapper()->mapProduct([
            'id' => 6, 'name' => 'Ammonium Nitrat / GÜRCÜSTAN / kq / 1.00 kq',
            'price' => ['discountedPrice' => 0.53],
            'productType' => ['id' => 401], 'subcategory' => ['id' => 1],
        ]);
        $this->assertSame('Ammonium Nitrat', $single['title']);
        $this->assertSame('kq', $single['unit']);
    }

    /**
     * Their productType for most fertilisers is the catch-all "Digər gübrələr",
     * leaving 4.5k products on the branch root. The names carry the nutrient.
     *
     * @dataProvider fertilizerNames
     */
    public function test_a_fertiliser_is_filed_by_what_its_name_says(string $name, string $slug): void
    {
        $this->seed(TaxonomySeeder::class);

        $listing = $this->mapper()->mapProduct([
            'id' => 1, 'name' => $name,
            'price' => ['discountedPrice' => 10],
            'productType' => ['id' => 160], // "Digər gübrələr"
            'subcategory' => ['id' => 1],   // Gübrələr
        ]);

        $this->assertSame(Category::where('slug', $slug)->value('id'), $listing['category_id']);
    }

    /** @return array<string, array{0:string,1:string}> */
    public static function fertilizerNames(): array
    {
        return [
            // A named compound wins over its grade: potassium nitrate carries
            // nitrogen but is not a complex fertiliser.
            'named compound beats the grade' => ['Potassium Nitrate 13-0-46', 'fertilizer-potassium-nitrate'],
            'urea by name' => ['Karbamid', 'fertilizer-urea'],
            'humic acid is organic' => ['Tarımix Humik Asit', 'fertilizer-organic'],
            // Two or more nutrients present: a genuine complex.
            'a balanced grade is a complex' => ['Asapowersprin 11-42-11', 'fertilizer-npk'],
            // One nutrient only: NOT a complex, whatever the grade looks like.
            'straight nitrogen is not a complex' => ['Nitromila 30-0-0', 'fertilizer-nitrogen'],
            'straight phosphorus' => ['Zerphos 0-35-0', 'fertilizer-phosphorus'],
            // Nothing to go on: stays on the branch root rather than guessing.
            'an unreadable name stays put' => ['Korflora', 'fertilizer'],
        ];
    }

    public function test_pesticides_are_left_on_the_parent_because_nothing_distinguishes_them(): void
    {
        $this->seed(TaxonomySeeder::class);

        // Every pesticide they publish is productType "Bütün pestisidlər" with
        // no attributes, so herbicide vs fungicide is not knowable. Landing on
        // the parent is correct; guessing a leaf would be worse.
        $listing = $this->mapper()->mapProduct([
            'id' => 2, 'name' => 'Avirmec EC / TÜRKİYƏ / litr / 1 litr',
            'price' => ['discountedPrice' => 6],
            'productType' => ['id' => 161],
            'subcategory' => ['id' => 3],
        ]);

        $this->assertSame(Category::where('slug', 'plant-protection')->value('id'), $listing['category_id']);
    }

    public function test_contact_details_are_absent_from_the_listing_payloads(): void
    {
        // The whole point of the separate endpoint: a crawler reading the
        // marketplace or a detail page must not find a phone number.
        $store = PartnerStore::create([
            'source' => 'tapagro', 'external_id' => '900', 'name' => 'Agro MMC',
            'phones' => [['raw' => '0503334455', 'e164' => '+994503334455']],
            'email' => 'sales@agro.az',
        ]);
        $listing = Listing::factory()->goods()->external()->create(['external_store_id' => $store->external_id]);

        foreach (["/api/listings", "/api/listings/{$listing->id}"] as $url) {
            $body = $this->getJson($url)->assertOk()->getContent();
            $this->assertStringNotContainsString('503334455', $body);
            $this->assertStringNotContainsString('sales@agro.az', $body);
        }
    }

    public function test_contact_details_are_served_on_request(): void
    {
        $store = PartnerStore::create([
            'source' => 'tapagro', 'external_id' => '901', 'name' => 'Agro MMC',
            'phones' => [
                ['raw' => '0503334455', 'e164' => '+994503334455'],
                // Upstream holds short codes and typos; they must not become
                // dead tel: links.
                ['raw' => '1655', 'e164' => null],
            ],
            'email' => 'sales@agro.az',
            'website' => 'agro.az',
        ]);
        $listing = Listing::factory()->goods()->external()->create(['external_store_id' => $store->external_id]);

        $this->getJson("/api/listings/{$listing->id}/contact")
            ->assertOk()
            ->assertJsonPath('data.seller', 'Agro MMC')
            ->assertJsonPath('data.phones.0.display', '+994 50 333 44 55')
            ->assertJsonPath('data.phones.0.tel', '+994503334455')
            ->assertJsonPath('data.phones.1.display', '1655')
            ->assertJsonPath('data.phones.1.tel', null)
            ->assertJsonPath('data.email', 'sales@agro.az')
            // Sellers type bare hosts as often as URLs.
            ->assertJsonPath('data.website', 'https://agro.az');
    }

    public function test_our_own_listings_expose_no_contact_endpoint(): void
    {
        // Our members are reached through booking and chat, not by handing out
        // their number to anyone who asks.
        $listing = Listing::factory()->goods()->create(['provider_id' => User::factory()]);

        $this->getJson("/api/listings/{$listing->id}/contact")->assertNotFound();
    }

    /** @dataProvider phoneFormats */
    public function test_partner_phone_numbers_become_dialable(string $raw, ?string $expected): void
    {
        $this->assertSame($expected, PhoneNormaliser::e164($raw));
    }

    /** @return array<string, array{0:string,1:?string}> */
    public static function phoneFormats(): array
    {
        return [
            // The shapes that actually occur in their data.
            'bare national' => ['508282828', '+994508282828'],
            'with trunk zero' => ['0553603269', '+994553603269'],
            'baku landline' => ['124503417', '+994124503417'],
            'already international' => ['+994 50 828 28 28', '+994508282828'],
            'short code is not a number' => ['1655', null],
            'nonsense' => ['n/a', null],
        ];
    }

    public function test_several_numbers_in_one_field_are_split(): void
    {
        $parsed = PhoneNormaliser::parse('0503334455 / 0124567890');

        $this->assertCount(2, $parsed);
        $this->assertSame('+994503334455', $parsed[0]['e164']);
        $this->assertSame('+994124567890', $parsed[1]['e164']);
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

    public function test_enrichment_gives_up_quickly_when_their_api_is_down(): void
    {
        $this->seed(TaxonomySeeder::class);
        Listing::factory()->goods()->external()->count(25)->create(['description' => null]);

        // Unreachable host: the run must stop after a few tries rather than
        // spend the hour timing out once per row.
        config()->set('marketplace.tapagro.retry_waits', [0, 0]);
        Http::fake(fn () => Http::response('gateway down', 502));

        $this->artisan('tapagro:sync --details --chunk=25')->assertSuccessful();

        // 3 products attempted, each retried by the client, then it gives up.
        $this->assertLessThanOrEqual(3 * 4, count(Http::recorded()));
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
            'storeId' => 2100,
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

    /**
     * A bulk import stamps every row with the time the import ran, so ordering
     * the catalogue by created_at stacked whichever partner synced last
     * entirely above the other. The partners must interleave.
     */
    public function test_the_partner_catalogues_are_mixed_rather_than_stacked(): void
    {
        // Tapagro imported first, tap.az later, exactly as a real sync would.
        Listing::factory()->count(15)->goods()->external()->create([
            'source' => ListingSource::Tapagro->value,
            'created_at' => now()->subDays(3),
        ]);
        Listing::factory()->count(15)->goods()->external()->create([
            'source' => ListingSource::TapAz->value,
            'created_at' => now(),
        ]);

        $sources = collect($this->getJson('/api/listings?per_page=20')->json('data'))
            ->pluck('source');

        // Neither partner may own the whole first page.
        $this->assertGreaterThan(0, $sources->filter(fn ($s) => $s === 'tapagro')->count());
        $this->assertGreaterThan(0, $sources->filter(fn ($s) => $s === 'tapaz')->count());
    }

    public function test_paging_the_mixed_feed_never_repeats_or_skips(): void
    {
        Listing::factory()->count(30)->goods()->external()->create([
            'source' => ListingSource::Tapagro->value,
            'created_at' => now()->subDays(3),
        ]);
        Listing::factory()->count(30)->goods()->external()->create([
            'source' => ListingSource::TapAz->value,
        ]);

        $ids = collect([1, 2, 3])->flatMap(
            fn ($p) => collect($this->getJson("/api/listings?per_page=20&page={$p}")->json('data'))->pluck('id')
        );

        $this->assertCount(60, $ids);
        $this->assertCount(60, $ids->unique());
    }

    /**
     * A fifth of the partner catalogue has no image at the source, and the feed
     * used to open on two placeholder cards.
     */
    public function test_imported_rows_with_a_photo_come_first(): void
    {
        $blank = Listing::factory()->goods()->external()->create(['photo_url' => null]);
        $shown = Listing::factory()->goods()->external()->create([
            'photo_url' => 'https://tap.azstatic.com/uploads/thumbnail/1.jpg',
        ]);

        $ids = $this->getJson('/api/listings')->assertOk()->json('data.*.id');

        $this->assertSame([$shown->id, $blank->id], $ids);
    }

    public function test_our_own_listings_are_not_reordered_for_want_of_a_photo(): void
    {
        $provider = User::factory()->create();
        $older = Listing::factory()->goods()->create([
            'provider_id' => $provider->id,
            'photo_url' => 'https://example.test/a.jpg',
            'created_at' => now()->subDay(),
        ]);
        $newest = Listing::factory()->goods()->create([
            'provider_id' => $provider->id,
            'photo_url' => null,
        ]);

        $ids = $this->getJson('/api/listings')->assertOk()->json('data.*.id');

        // Newest first, exactly as before: a member posting without a picture
        // must not be buried.
        $this->assertSame([$newest->id, $older->id], $ids);
    }

    public function test_a_featured_listing_leads_the_imported_catalogue(): void
    {
        $plain = Listing::factory()->goods()->external()->create([
            'photo_url' => 'https://example.test/a.jpg',
        ]);
        $second = Listing::factory()->goods()->external()->create([
            'photo_url' => 'https://example.test/b.jpg', 'featured_rank' => 2,
        ]);
        $first = Listing::factory()->goods()->external()->create([
            'photo_url' => 'https://example.test/c.jpg', 'featured_rank' => 1,
        ]);

        $ids = $this->getJson('/api/listings')->assertOk()->json('data.*.id');

        // The front row leads; within it the order rotates daily.
        $this->assertEqualsCanonicalizing([$first->id, $second->id], array_slice($ids, 0, 2));
        $this->assertSame($plain->id, $ids[2]);
    }

    public function test_the_featured_front_row_rotates_daily(): void
    {
        $featured = Listing::factory()->goods()->external()->count(8)->sequence(
            fn ($s) => ['photo_url' => 'https://example.test/f.jpg', 'featured_rank' => $s->index + 1],
        )->create()->pluck('id')->all();
        Listing::factory()->goods()->external()->count(4)->create(['photo_url' => 'https://example.test/p.jpg']);

        $today = array_slice($this->getJson('/api/listings')->json('data.*.id'), 0, 8);
        $this->assertEqualsCanonicalizing($featured, $today);

        $changed = false;
        foreach (range(1, 5) as $n) {
            $this->travel(1)->days();
            $next = array_slice($this->getJson('/api/listings')->json('data.*.id'), 0, 8);
            $this->assertEqualsCanonicalizing($featured, $next);
            if ($next !== $today) {
                $changed = true;
                break;
            }
        }
        $this->assertTrue($changed, 'the featured row never rotated');
    }

    public function test_featuring_never_lifts_an_import_above_our_own_listings(): void
    {
        $featured = Listing::factory()->goods()->external()->create(['featured_rank' => 1]);
        $native = Listing::factory()->goods()->create(['provider_id' => User::factory()]);

        $ids = $this->getJson('/api/listings')->assertOk()->json('data.*.id');

        $this->assertSame([$native->id, $featured->id], $ids);
    }

    public function test_the_feature_command_ranks_in_the_order_given_and_clears(): void
    {
        $a = Listing::factory()->goods()->external()->create();
        $b = Listing::factory()->goods()->external()->create();
        $file = tempnam(sys_get_temp_dir(), 'feat').'.json';
        file_put_contents($file, json_encode([$b->id, $a->id]));

        $this->artisan('listings:feature', ['file' => $file])->assertSuccessful();
        $this->assertSame(1, $b->fresh()->featured_rank);
        $this->assertSame(2, $a->fresh()->featured_rank);

        // Re-running replaces the set rather than adding to it.
        $this->artisan('listings:feature', ['--clear' => true])->assertSuccessful();
        $this->assertNull($b->fresh()->featured_rank);
        @unlink($file);
    }

    public function test_discovery_can_be_narrowed_to_our_own_listings(): void
    {
        $category = Category::factory()->goods()->create();
        Listing::factory()->goods()->create(['category_id' => $category->id, 'title' => 'Bizim buğda']);
        Listing::factory()->goods()->external()->create(['category_id' => $category->id, 'title' => 'Partnyor buğda']);

        // The sitemap asks for ours only: an imported row's page is a stub that
        // links out, so it is the partner's page that belongs in search.
        $res = $this->getJson('/api/listings?source=fermachi')->assertOk();
        $titles = array_column($res->json('data'), 'title');
        $this->assertContains('Bizim buğda', $titles);
        $this->assertNotContains('Partnyor buğda', $titles);

        // Unfiltered, the feed still shows both.
        $all = array_column($this->getJson('/api/listings')->assertOk()->json('data'), 'title');
        $this->assertContains('Partnyor buğda', $all);

        $this->getJson('/api/listings?source=nonsense')->assertStatus(422);
    }
}
