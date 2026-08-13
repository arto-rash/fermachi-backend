<?php

namespace Tests\Feature;

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\PartnerStore;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Importing a reviewed tap.az shortlist.
 *
 * These rows carry a seller's phone number, so the tests that matter most are
 * the ones about the number: that it never rides along in a listing payload,
 * that it is reachable only through the throttled reveal, and that one command
 * takes it back off the platform again.
 */
class TapAzImportTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        $this->seed(TaxonomySeeder::class);
        $this->file = tempnam(sys_get_temp_dir(), 'tapaz').'.csv';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    /** @param array<int, array<int, string>> $rows */
    private function csv(array $rows): string
    {
        $fh = fopen($this->file, 'w');
        fputcsv($fh, ['category', 'title', 'price', 'region', 'match', 'url', 'phone', 'reveal_status', 'reveal_error', 'photo']);
        foreach ($rows as $r) {
            fputcsv($fh, $r);
        }
        fclose($fh);

        return $this->file;
    }

    private function row(string $title, string $id, string $phone = '994501112233', string $status = 'revealed'): array
    {
        return ['ev-ve-bag-ucun/bag-bostan', $title, '120.5', 'Bakı', 'crops',
            "https://tap.az/elanlar/ev-ve-bag-ucun/bag-bostan/{$id}", $phone, $status, '',
            "https://tap.azstatic.com/uploads/thumbnail/{$id}.jpg"];
    }

    public function test_an_ad_becomes_a_listing_with_no_link_back(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([$this->row('Yonca toxumu', '111')])])
            ->assertSuccessful();

        $listing = Listing::query()->where('source', 'tapaz')->sole();

        $this->assertSame('Yonca toxumu', $listing->title);
        $this->assertSame('111', $listing->external_id);
        // These do not route anywhere: the seller is reached by phone instead.
        $this->assertNull($listing->external_url);
        $this->assertNull($listing->provider_id);
        $this->assertTrue($listing->isExternal());
    }

    public function test_the_title_decides_the_category_not_the_broad_tap_az_one(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([
            $this->row('Yonca toxumu', '1'),
            $this->row('Otbiçən "Husqvarna 253 S"', '2'),
            $this->row('Damcı suvarma borusu', '3'),
        ])])->assertSuccessful();

        $slugs = Listing::query()->where('source', 'tapaz')
            ->join('categories', 'categories.id', '=', 'listings.category_id')
            ->pluck('categories.slug', 'listings.external_id');

        // All three arrive under one tap.az category; only the title separates them.
        $this->assertSame('seed', $slugs['1']);
        $this->assertSame('machinery-for-sale', $slugs['2']);
        $this->assertSame('irrigation-systems', $slugs['3']);
    }

    public function test_a_number_never_appears_in_a_listing_payload(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([$this->row('Yonca toxumu', '111')])]);
        $listing = Listing::query()->where('source', 'tapaz')->sole();

        $this->getJson("/api/listings/{$listing->id}")
            ->assertOk()
            ->assertDontSee('994501112233')
            ->assertDontSee('+994501112233');

        $this->getJson('/api/listings')->assertOk()->assertDontSee('994501112233');
    }

    public function test_the_number_is_served_only_by_the_reveal(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([$this->row('Yonca toxumu', '111')])]);
        $listing = Listing::query()->where('source', 'tapaz')->sole();

        $this->getJson("/api/listings/{$listing->id}/contact")
            ->assertOk()
            ->assertJsonPath('data.phones.0.tel', '+994501112233')
            ->assertJsonPath('data.phones.0.display', '+994 50 111 22 33');
    }

    public function test_an_imported_ad_cannot_be_ordered(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([$this->row('Yonca toxumu', '111')])]);
        $listing = Listing::query()->where('source', 'tapaz')->sole();

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->postJson('/api/bookings', [
                'listing_id' => $listing->id,
                'start_date' => now()->addDays(3)->toDateString(),
                'end_date' => now()->addDays(4)->toDateString(),
            ])
            ->assertStatus(422);
    }

    public function test_one_seller_covers_all_their_ads(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([
            $this->row('Otbiçən Bosch', '1', '994501112233'),
            $this->row('Otbiçən Makute', '2', '994501112233'),
            $this->row('Yonca toxumu', '3', '994557778899'),
        ])])->assertSuccessful();

        // Two numbers, so two sellers, not three.
        $this->assertSame(2, PartnerStore::query()->where('source', 'tapaz')->count());
        $ids = Listing::query()->where('source', 'tapaz')->pluck('external_store_id', 'external_id');
        $this->assertSame($ids['1'], $ids['2']);
        $this->assertNotSame($ids['1'], $ids['3']);
    }

    public function test_a_failed_reveal_is_skipped_rather_than_imported_blank(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([
            $this->row('Yonca toxumu', '1'),
            $this->row('Otbiçən', '2', '', 'verification_required'),
            $this->row('Kotan', '3', '', 'error'),
        ])])->assertSuccessful();

        $this->assertSame(1, Listing::query()->where('source', 'tapaz')->count());
    }

    public function test_reimporting_updates_rather_than_duplicates_and_hides_what_left(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([
            $this->row('Yonca toxumu', '1'),
            $this->row('Otbiçən', '2'),
        ])]);

        $this->artisan('tapaz:import', ['file' => $this->csv([$this->row('Yonca toxumu 2kq', '1')])]);

        $this->assertSame(2, Listing::query()->where('source', 'tapaz')->count());
        $this->assertSame('Yonca toxumu 2kq', Listing::query()->where('external_id', '1')->value('title'));
        // Gone from the file, so hidden - never deleted, so it keeps its id.
        $this->assertSame(
            ListingStatus::Inactive,
            Listing::query()->where('external_id', '2')->value('status'),
        );
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->artisan('tapaz:import', [
            'file' => $this->csv([$this->row('Yonca toxumu', '1')]),
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertSame(0, Listing::query()->where('source', 'tapaz')->count());
        $this->assertSame(0, PartnerStore::query()->where('source', 'tapaz')->count());
    }

    public function test_the_consent_basis_is_recorded_on_the_seller(): void
    {
        $this->artisan('tapaz:import', [
            'file' => $this->csv([$this->row('Yonca toxumu', '1')]),
            '--expires' => '2026-11-12',
            '--consent' => 'phoned 2026-08-10',
        ]);

        $store = PartnerStore::query()->where('source', 'tapaz')->sole();
        $this->assertSame('phoned 2026-08-10', $store->consent_basis);
        $this->assertNotNull($store->consent_recorded_at);
        $this->assertSame('2026-11-12', $store->contact_expires_at->toDateString());
    }

    public function test_purging_removes_the_numbers_but_keeps_the_ads(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([$this->row('Yonca toxumu', '1')])]);

        $this->artisan('tapaz:purge')->assertSuccessful();

        $store = PartnerStore::query()->where('source', 'tapaz')->sole();
        $this->assertSame([], $store->phones);
        $this->assertSame('withdrawn', $store->consent_basis);

        $listing = Listing::query()->where('source', 'tapaz')->sole();
        $this->assertSame(ListingStatus::Available, $listing->status);

        // Nothing left to reveal.
        $this->getJson("/api/listings/{$listing->id}/contact")
            ->assertOk()
            ->assertJsonPath('data.phones', []);
    }

    public function test_purging_one_number_leaves_the_others_alone(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([
            $this->row('Yonca toxumu', '1', '994501112233'),
            $this->row('Otbiçən', '2', '994557778899'),
        ])]);

        $this->artisan('tapaz:purge', ['--phone' => ['994501112233']])->assertSuccessful();

        $stores = PartnerStore::query()->where('source', 'tapaz')->get();
        $this->assertCount(1, $stores->filter(fn ($s) => $s->phones === []));
        $this->assertCount(1, $stores->filter(fn ($s) => $s->phones !== []));
    }

    public function test_expired_contacts_are_the_only_ones_a_scheduled_purge_touches(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([
            $this->row('Yonca toxumu', '1', '994501112233'),
            $this->row('Otbiçən', '2', '994557778899'),
        ])]);

        $stores = PartnerStore::query()->where('source', 'tapaz')->orderBy('id')->get();
        $stores[0]->update(['contact_expires_at' => now()->subDay()]);
        $stores[1]->update(['contact_expires_at' => now()->addMonth()]);

        $this->artisan('tapaz:purge', ['--expired' => true])->assertSuccessful();

        $this->assertSame([], $stores[0]->fresh()->phones);
        $this->assertNotSame([], $stores[1]->fresh()->phones);
    }

    public function test_purging_with_listings_hides_the_ads_too(): void
    {
        $this->artisan('tapaz:import', ['file' => $this->csv([$this->row('Yonca toxumu', '1')])]);

        $this->artisan('tapaz:purge', ['--listings' => true])->assertSuccessful();

        $this->assertSame(
            ListingStatus::Inactive,
            Listing::query()->where('source', 'tapaz')->value('status'),
        );
    }

    /**
     * Their feed hands out a 175px thumbnail. The bigger `large` and `full`
     * copies carry a tap.az watermark, so `medium` is the largest they publish
     * clean and is what we point at.
     */
    public function test_the_ad_photo_is_hotlinked_at_the_size_each_surface_needs(): void
    {
        $with = ['ev-ve-bag-ucun/bag-bostan', 'Otbiçən', '100', 'Bakı', 'machinery',
            'https://tap.az/elanlar/ev-ve-bag-ucun/bag-bostan/1', '994501112233', 'revealed', '',
            'https://tap.azstatic.com/uploads/thumbnail/1.jpg'];
        $without = ['ev-ve-bag-ucun/bag-bostan', 'Kotan', '100', 'Bakı', 'machinery',
            'https://tap.az/elanlar/ev-ve-bag-ucun/bag-bostan/2', '994501112233', 'revealed', '', ''];

        $this->artisan('tapaz:import', ['file' => $this->csv([$with, $without])])->assertSuccessful();

        $rows = Listing::query()->where('source', 'tapaz')->get()->keyBy('external_id');
        // Never `large` or `full`: those are the watermarked copies.
        $this->assertSame('https://tap.azstatic.com/uploads/medium/1.jpg', $rows['1']->photo_url);
        $this->assertSame(['https://tap.azstatic.com/uploads/medium/1.jpg'], $rows['1']->photos);
        // No photo rather than a broken one: the clients draw a placeholder.
        $this->assertNull($rows['2']->photo_url);
        $this->assertSame([], $rows['2']->photos);
    }
}
