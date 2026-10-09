<?php

namespace Tests\Feature;

use App\Enums\AuctionStatus;
use App\Enums\UserRole;
use App\Models\Auction;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Staff correcting their own stock after it is up: the photograph and the name
 * off a supplier's sheet are routinely wrong, and a lot nobody has bid on can
 * still be fixed. One bid and it freezes for everyone, admin included.
 */
class AdminLotEditTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $seller;

    protected Listing $listing;

    protected Auction $auction;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markTestSkipped('HƏRRAC (disabled): auctions are switched off. Remove this line to bring them back.');
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        Notification::fake();
        Storage::fake('public');
        config()->set('uploads.disk', 'public');

        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
        $this->seller = User::factory()->create();
        $this->seller->assignRole(UserRole::Member->value);

        $this->listing = Listing::factory()->auction()->create([
            'provider_id' => $this->seller->id,
            'title' => 'MTZ 1221 (2012)',
            'photos' => ['https://cdn.test/old.jpg'],
            'photo_url' => 'https://cdn.test/old.jpg',
        ]);
        $this->auction = Auction::factory()->create([
            'listing_id' => $this->listing->id,
            'seller_id' => $this->seller->id,
            'status' => AuctionStatus::Live->value,
            'starting_price' => 500,
            'bid_count' => 0,
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function payload(array $overrides = []): array
    {
        return array_replace([
            'category_id' => $this->listing->category_id,
            'type' => 'goods',
            'sale_mode' => 'auction',
            'lot_grade' => $this->listing->lot_grade?->value ?? 'parts',
            'title' => $this->listing->title,
            // The shared request still validates the auction block on update,
            // even though the controller ignores it there.
            'auction' => ['starting_price' => 500, 'duration_days' => 7],
        ], $overrides);
    }

    public function test_an_admin_may_fix_a_live_lot_nobody_has_bid_on(): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/provider/listings/{$this->listing->id}", $this->payload([
            'title' => 'MTZ 1221 (2013)',
            'photo_urls' => ['https://cdn.test/new.jpg'],
        ]))->assertOk();

        $this->listing->refresh();
        $this->assertSame('MTZ 1221 (2013)', $this->listing->title);
        $this->assertSame(['https://cdn.test/new.jpg'], $this->listing->photos);
        // The card everywhere reads photos[0]; the legacy field must agree.
        $this->assertSame('https://cdn.test/new.jpg', $this->listing->photo_url);
    }

    public function test_an_admins_own_correction_does_not_go_back_to_moderation(): void
    {
        $this->listing->update(['approval_status' => 'approved', 'approved_at' => now()]);
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/provider/listings/{$this->listing->id}", $this->payload([
            'title' => 'Düzəliş',
        ]))->assertOk();

        $this->assertSame('approved', $this->listing->refresh()->approval_status->value);
    }

    public function test_one_bid_freezes_the_lot_for_the_admin_too(): void
    {
        $this->auction->update(['bid_count' => 1]);
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/provider/listings/{$this->listing->id}", $this->payload([
            'title' => 'Sonradan dəyişdi',
        ]))->assertStatus(422)->assertJsonValidationErrors('listing');

        $this->assertSame('MTZ 1221 (2012)', $this->listing->refresh()->title);
    }

    public function test_the_seller_is_still_frozen_on_a_live_lot(): void
    {
        Sanctum::actingAs($this->seller);

        $this->putJson("/api/provider/listings/{$this->listing->id}", $this->payload([
            'title' => 'Satıcı dəyişir',
        ]))->assertStatus(422)->assertJsonValidationErrors('listing');
    }

    public function test_the_uncropped_original_is_kept_beside_the_photo(): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/provider/listings/{$this->listing->id}", $this->payload([
            'photo_urls' => ['https://cdn.test/cropped.jpg'],
            'photo_originals' => ['https://cdn.test/full.jpg'],
        ]))->assertOk()
            ->assertJsonPath('data.photos_original', ['https://cdn.test/full.jpg']);

        $this->assertSame(['https://cdn.test/full.jpg'], $this->listing->refresh()->photos_original);
    }

    // ---- Cropping a picture that is already stored ---------------------------

    private function storedPhoto(int $w = 800, int $h = 600): string
    {
        $file = UploadedFile::fake()->image('yard.jpg', $w, $h);
        Sanctum::actingAs($this->admin);
        $res = $this->postJson('/api/uploads/image', ['file' => $file])->assertCreated();

        return $res->json('url');
    }

    public function test_cropping_writes_a_new_file_and_leaves_the_original(): void
    {
        $url = $this->storedPhoto();
        $before = Storage::disk('public')->files('listings');

        $res = $this->postJson('/api/uploads/crop', [
            'url' => $url, 'x' => 0, 'y' => 0.25, 'w' => 1, 'h' => 0.5,
        ])->assertCreated();

        $after = Storage::disk('public')->files('listings');
        $this->assertCount(count($before) + 1, $after);
        $this->assertNotSame($url, $res->json('url'));
        // The source is untouched, which is what makes the crop reopenable.
        $this->assertTrue(Storage::disk('public')->exists($before[0]));

        $size = getimagesizefromstring(Storage::disk('public')->get($res->json('path')));
        $this->assertSame(800, $size[0]);
        $this->assertSame(300, $size[1]);
    }

    public function test_a_picture_on_somebody_elses_host_is_refused(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/uploads/crop', [
            'url' => 'https://example.test/listings/theirs.jpg', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 0.5,
        ])->assertStatus(422)->assertJsonValidationErrors('url');
    }

    public function test_a_path_that_climbs_out_of_the_uploads_prefix_is_refused(): void
    {
        $url = $this->storedPhoto();
        $base = substr($url, 0, strrpos($url, '/listings/'));

        $this->postJson('/api/uploads/crop', [
            'url' => $base.'/listings/../../.env', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 0.5,
        ])->assertStatus(422)->assertJsonValidationErrors('url');
    }

    public function test_cropping_needs_an_account(): void
    {
        $this->postJson('/api/uploads/crop', [
            'url' => 'https://example.test/x.jpg', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1,
        ])->assertUnauthorized();
    }
}
