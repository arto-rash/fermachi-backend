<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\LotGrade;
use App\Enums\UserRole;
use App\Models\Auction;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use App\Support\HouseSeller;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * Loading a seller's disposal sheet as lots, staging them while the
 * photographs are taken, and opening them once they are in.
 */
class AuctionSheetImportTest extends TestCase
{
    use RefreshDatabase;

    protected int $categoryId;

    protected string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        Notification::fake();

        User::factory()->create()->assignRole(UserRole::Admin->value);
        $this->categoryId = Category::query()->where('type', 'goods')->firstOrFail()->id;
        $this->file = tempnam(sys_get_temp_dir(), 'sheet').'.csv';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    /** @param  list<string>  $rows */
    private function sheet(array $rows): string
    {
        file_put_contents($this->file, implode("\n", array_merge(
            ['# a page of the sheet', 'mkt_code,barcode,year,model,note,unit,price'],
            $rows,
        ))."\n");

        return $this->file;
    }

    private function import(array $options = []): PendingCommand
    {
        return $this->artisan('auctions:import-sheet', array_replace([
            'file' => $this->file,
            '--category' => $this->categoryId,
        ], $options));
    }

    public function test_a_row_becomes_a_staged_lot_under_the_house_account(): void
    {
        $this->sheet(['MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100']);

        $this->import()->assertSuccessful();

        $listing = Listing::query()->where('attributes->mkt_code', 'MKT107664')->firstOrFail();
        $this->assertSame(HouseSeller::id(), $listing->provider_id);
        $this->assertSame('MTZ 80X (2004)', $listing->title);
        $this->assertSame(LotGrade::Parts, $listing->lot_grade);
        $this->assertSame('ədəd', $listing->unit);
        // A lot carries no fixed price; the auction row holds the numbers.
        $this->assertNull($listing->price);

        $attributes = $listing->getAttribute('attributes');
        $this->assertSame('MTZ', $attributes['make']);
        $this->assertSame('80X', $attributes['model']);
        $this->assertSame(2004, $attributes['year']);
        $this->assertSame('1110008620', $attributes['barcode']);
        // The sheet's references are not the machine's serial number, so the
        // condition report does not claim one.
        $this->assertArrayNotHasKey('serial_number', $attributes);

        $lot = $listing->latestAuction;
        $this->assertSame(AuctionStatus::Scheduled, $lot->status);
        $this->assertSame(2100, (int) $lot->starting_price);
        $this->assertSame(14, (int) $lot->duration_days);
        $this->assertTrue($lot->starts_at->isFuture());
    }

    public function test_the_sheets_own_columns_are_carried_and_the_dqn_is_not(): void
    {
        $this->sheet(['MKT107743,1110007327,2013,MTZ 1221,,ədəd,4000']);

        $this->import()->assertSuccessful();

        $attributes = Listing::query()->where('attributes->mkt_code', 'MKT107743')->firstOrFail()
            ->getAttribute('attributes');

        // Postgres stores jsonb with its own key order, so compare the set.
        $keys = array_keys($attributes);
        sort($keys);
        $this->assertSame(['barcode', 'make', 'mkt_code', 'model', 'year'], $keys);
    }

    public function test_a_metallom_row_is_scrap_and_says_its_price_is_per_tonne(): void
    {
        $this->sheet(['MKT107669,1110023467,,T150 Buldozer,metallom,ton,440']);

        $this->import()->assertSuccessful();

        $listing = Listing::query()->where('attributes->mkt_code', 'MKT107669')->firstOrFail();
        // Scrap whatever the default grade is: the sheet marked this one.
        $this->assertSame(LotGrade::Scrap, $listing->lot_grade);
        $this->assertSame('T150 Buldozer, metallom (1 ton)', $listing->title);
        $this->assertStringContainsString('1 ton üçündür', $listing->description);
        $this->assertSame('ton', $listing->unit);
        $this->assertArrayNotHasKey('year', $listing->getAttribute('attributes'));
    }

    public function test_the_default_grade_is_overridable(): void
    {
        $this->sheet(['MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100']);

        $this->import(['--grade' => 'reparable'])->assertSuccessful();

        $this->assertSame(
            LotGrade::Reparable,
            Listing::query()->where('attributes->mkt_code', 'MKT107664')->firstOrFail()->lot_grade,
        );
    }

    public function test_running_it_again_skips_rows_it_has_already_made(): void
    {
        $this->sheet(['MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100']);
        $this->import()->assertSuccessful();

        // The next page of the sheet arrives, appended to the same file.
        $this->sheet([
            'MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100',
            'MKT107668,1110007660,2012,MTZ 80X,,ədəd,2000',
        ]);
        $this->import()->expectsOutputToContain('already listed')->assertSuccessful();

        $this->assertSame(1, Listing::query()->where('attributes->mkt_code', 'MKT107664')->count());
        $this->assertSame(2, Listing::query()->whereNotNull('attributes->mkt_code')->count());
    }

    public function test_a_code_repeated_inside_one_sheet_is_refused_before_anything_is_written(): void
    {
        $this->sheet([
            'MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100',
            'MKT107664,1110009999,2012,MTZ 80X,,ədəd,2000',
        ]);

        $this->import()->assertFailed();

        $this->assertSame(0, Listing::query()->count());
    }

    public function test_an_unusable_price_is_refused_before_anything_is_written(): void
    {
        $this->sheet([
            'MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100',
            'MKT107668,1110007660,2012,MTZ 80X,,ədəd,two thousand',
        ]);

        $this->import()->assertFailed();

        $this->assertSame(0, Listing::query()->count());
    }

    public function test_a_sheet_with_the_wrong_columns_is_refused(): void
    {
        file_put_contents($this->file, "code,price\nMKT107664,2100\n");

        $this->import()->assertFailed();

        $this->assertSame(0, Listing::query()->count());
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->sheet(['MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100']);

        $this->import(['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, Listing::query()->count());
    }

    public function test_opening_at_once_is_still_possible(): void
    {
        $this->sheet(['MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100']);

        $this->import(['--start-in-days' => 0])->assertSuccessful();

        $listing = Listing::query()->where('attributes->mkt_code', 'MKT107664')->firstOrFail();
        $this->assertSame(AuctionStatus::Live, $listing->latestAuction->status);
    }

    // ---- Releasing -----------------------------------------------------------

    public function test_a_staged_lot_with_no_photo_is_held_back(): void
    {
        $this->sheet(['MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100']);
        $this->import()->assertSuccessful();

        $this->artisan('auctions:release', ['--all' => true])
            ->expectsOutputToContain('no photo yet')
            ->assertSuccessful();

        $listing = Listing::query()->where('attributes->mkt_code', 'MKT107664')->firstOrFail();
        $this->assertSame(AuctionStatus::Scheduled, $listing->latestAuction->status);
    }

    public function test_a_photographed_lot_opens_and_its_run_is_measured_from_today(): void
    {
        $this->sheet(['MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100']);
        $this->import()->assertSuccessful();

        $listing = Listing::query()->where('attributes->mkt_code', 'MKT107664')->firstOrFail();
        $listing->update(['photos' => ['https://example.test/mtz.jpg'], 'photo_url' => 'https://example.test/mtz.jpg']);

        $this->artisan('auctions:release', ['codes' => ['MKT107664']])->assertSuccessful();

        $lot = $listing->latestAuction->refresh();
        $this->assertSame(AuctionStatus::Live, $lot->status);
        // Fourteen days from release, not from the date it was staged for.
        $this->assertSame(now()->addDays(14)->toDateString(), $lot->ends_at->toDateString());
        $this->assertSame($lot->ends_at->toDateTimeString(), $lot->original_ends_at->toDateTimeString());
    }

    public function test_force_opens_a_lot_that_still_has_no_photo(): void
    {
        $this->sheet(['MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100']);
        $this->import()->assertSuccessful();

        $this->artisan('auctions:release', ['--all' => true, '--force' => true])->assertSuccessful();

        $this->assertSame(
            AuctionStatus::Live,
            Listing::query()->where('attributes->mkt_code', 'MKT107664')->firstOrFail()->latestAuction->status,
        );
    }

    public function test_release_needs_either_codes_or_all(): void
    {
        $this->artisan('auctions:release')->assertFailed();
    }

    public function test_a_release_dry_run_changes_nothing(): void
    {
        $this->sheet(['MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100']);
        $this->import()->assertSuccessful();

        $this->artisan('auctions:release', ['--all' => true, '--force' => true, '--dry-run' => true])
            ->assertSuccessful();

        $this->assertSame(
            AuctionStatus::Scheduled,
            Auction::query()->firstOrFail()->status,
        );
    }

    // ---- Re-grading ----------------------------------------------------------

    public function test_lots_are_re_graded_by_the_sellers_own_code(): void
    {
        $this->sheet([
            'MKT107664,1110008620,2004,MTZ 80X,,ədəd,2100',
            'MKT107668,1110007660,2012,MTZ 80X,,ədəd,2000',
        ]);
        $this->import()->assertSuccessful();

        $this->artisan('auctions:lot-grade', ['grade' => 'reparable', 'codes' => ['MKT107664']])
            ->assertSuccessful();

        $this->assertSame(
            LotGrade::Reparable,
            Listing::query()->where('attributes->mkt_code', 'MKT107664')->firstOrFail()->lot_grade,
        );
        $this->assertSame(
            LotGrade::Parts,
            Listing::query()->where('attributes->mkt_code', 'MKT107668')->firstOrFail()->lot_grade,
        );
    }

    public function test_a_code_that_is_not_there_is_reported_rather_than_ignored(): void
    {
        $this->artisan('auctions:lot-grade', ['grade' => 'scrap', 'codes' => ['MKT999999']])
            ->expectsOutputToContain('not found')
            ->assertSuccessful();
    }

    public function test_an_unknown_grade_is_refused(): void
    {
        $this->artisan('auctions:lot-grade', ['grade' => 'shiny', 'codes' => ['MKT107664']])->assertFailed();
    }
}
