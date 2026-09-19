<?php

namespace Tests\Feature;

use App\Enums\ListingType;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Support\HouseSeller;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * Yard stock: machines held in quantity, photographed as a group and sold by
 * agreement. Not auction lots, which are one identified machine opening at a
 * figure.
 */
class StockListingTest extends TestCase
{
    use RefreshDatabase;

    protected int $categoryId;

    /** @var list<string> */
    protected array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        Notification::fake();
        Storage::fake('public');

        User::factory()->create()->assignRole(UserRole::Admin->value);
        $this->categoryId = Category::query()->where('type', 'goods')->firstOrFail()->id;
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function image(): string
    {
        $path = sys_get_temp_dir().'/'.uniqid('stock-', true).'.png';
        $gd = imagecreatetruecolor(4, 4);
        imagepng($gd, $path);
        imagedestroy($gd);
        $this->files[] = $path;

        return $path;
    }

    /** @param  list<array<string, mixed>>  $entries */
    private function manifest(array $entries): string
    {
        $path = sys_get_temp_dir().'/'.uniqid('manifest-', true).'.json';
        file_put_contents($path, json_encode($entries));
        $this->files[] = $path;

        return $path;
    }

    private function addStock(string $manifest, array $options = []): PendingCommand
    {
        return $this->artisan('listings:add-stock', array_replace(['manifest' => $manifest], $options));
    }

    public function test_stock_is_posted_under_the_house_account_with_no_price(): void
    {
        $manifest = $this->manifest([[
            'title' => 'Pambıqyığan CASE IH',
            'category_id' => $this->categoryId,
            'description' => 'CASE IH pambıqyığan kombaynları.',
            'photos' => [$this->image(), $this->image()],
        ]]);

        $this->addStock($manifest)->assertSuccessful();

        $listing = Listing::query()->where('title', 'Pambıqyığan CASE IH')->firstOrFail();
        $this->assertSame(HouseSeller::id(), $listing->provider_id);
        $this->assertSame(ListingType::Goods, $listing->type);
        // No price is the whole point: that is what renders as
        // "Qiymət razılaşma ilə" on the card and the detail page.
        $this->assertNull($listing->price);
        $this->assertCount(2, $listing->photos);
        $this->assertSame($listing->photos[0], $listing->photo_url);
        // Posted by an admin, so it is live rather than queued for review.
        $this->assertNotNull($listing->approved_at);
    }

    public function test_stock_is_not_an_auction_lot(): void
    {
        $manifest = $this->manifest([[
            'title' => 'Çiləyici qurğular',
            'category_id' => $this->categoryId,
            'photos' => [$this->image()],
        ]]);

        $this->addStock($manifest)->assertSuccessful();

        $listing = Listing::query()->where('title', 'Çiləyici qurğular')->firstOrFail();
        $this->assertNull($listing->latestAuction);
        $this->assertNull($listing->lot_grade);
    }

    public function test_running_it_again_skips_what_is_already_listed(): void
    {
        $entry = [
            'title' => 'Kultivator CANSA',
            'category_id' => $this->categoryId,
            'photos' => [$this->image()],
        ];

        $this->addStock($this->manifest([$entry]))->assertSuccessful();
        $this->addStock($this->manifest([$entry]))->expectsOutputToContain('already listed')->assertSuccessful();

        $this->assertSame(1, Listing::query()->where('title', 'Kultivator CANSA')->count());
    }

    public function test_a_quantity_is_carried_when_the_yard_has_been_counted(): void
    {
        $manifest = $this->manifest([[
            'title' => 'Mala CANSA',
            'category_id' => $this->categoryId,
            'photos' => [$this->image()],
            'quantity' => 12,
            'unit' => 'ədəd',
        ]]);

        $this->addStock($manifest)->assertSuccessful();

        $listing = Listing::query()->where('title', 'Mala CANSA')->firstOrFail();
        $this->assertSame('12.00', (string) $listing->quantity_available);
        $this->assertSame('ədəd', $listing->unit);
    }

    public function test_a_service_category_is_refused_before_anything_is_written(): void
    {
        $rental = Category::query()->where('type', 'rental')->firstOrFail();
        $manifest = $this->manifest([[
            'title' => 'Traktor',
            'category_id' => $rental->id,
            'photos' => [$this->image()],
        ]]);

        $this->addStock($manifest)->assertFailed();

        $this->assertSame(0, Listing::query()->count());
    }

    public function test_stock_with_no_photo_is_refused(): void
    {
        $manifest = $this->manifest([[
            'title' => 'Nə olduğu bilinmir',
            'category_id' => $this->categoryId,
            'photos' => [],
        ]]);

        $this->addStock($manifest)->assertFailed();

        $this->assertSame(0, Listing::query()->count());
    }

    public function test_one_bad_entry_stops_the_whole_manifest(): void
    {
        $manifest = $this->manifest([
            ['title' => 'Yaxşı', 'category_id' => $this->categoryId, 'photos' => [$this->image()]],
            ['title' => '', 'category_id' => $this->categoryId, 'photos' => [$this->image()]],
        ]);

        $this->addStock($manifest)->assertFailed();

        $this->assertSame(0, Listing::query()->count());
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $manifest = $this->manifest([[
            'title' => 'Frez',
            'category_id' => $this->categoryId,
            'photos' => [$this->image()],
        ]]);

        $this->addStock($manifest, ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, Listing::query()->count());
        $this->assertEmpty(Storage::disk('public')->files('listings'));
    }
}
