<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_a_member_can_upload_a_listing_image(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        $res = $this->postJson('/api/uploads/image', [
            'file' => UploadedFile::fake()->image('listing.jpg', 1024, 768),
        ])->assertCreated()->assertJsonStructure(['url', 'path']);

        Storage::disk('public')->assertExists($res->json('path'));
    }

    /** The avatar flow: circular picker on the client, actual crop here. */
    public function test_a_crop_rectangle_crops_the_stored_image(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        $res = $this->postJson('/api/uploads/image', [
            'file' => UploadedFile::fake()->image('avatar.jpg', 1000, 800),
            'crop_x' => 100,
            'crop_y' => 50,
            'crop_w' => 400,
            'crop_h' => 400,
        ])->assertCreated();

        [$w, $h] = getimagesize(Storage::disk('public')->path($res->json('path')));
        $this->assertSame([400, 400], [$w, $h]);
    }

    /** A rect that overhangs the bitmap clamps instead of erroring the upload. */
    public function test_an_out_of_bounds_crop_clamps(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        $res = $this->postJson('/api/uploads/image', [
            'file' => UploadedFile::fake()->image('avatar.jpg', 500, 500),
            'crop_x' => 300,
            'crop_y' => 300,
            'crop_w' => 400,
            'crop_h' => 400,
        ])->assertCreated();

        [$w, $h] = getimagesize(Storage::disk('public')->path($res->json('path')));
        $this->assertSame([200, 200], [$w, $h]);
    }

    public function test_a_large_crop_is_downscaled_for_storage(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        $res = $this->postJson('/api/uploads/image', [
            'file' => UploadedFile::fake()->image('avatar.jpg', 3000, 3000),
            'crop_x' => 0,
            'crop_y' => 0,
            'crop_w' => 3000,
            'crop_h' => 3000,
        ])->assertCreated();

        [$w, $h] = getimagesize(Storage::disk('public')->path($res->json('path')));
        $this->assertSame([1024, 1024], [$w, $h]);
    }

    public function test_non_image_uploads_are_rejected(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        $this->postJson('/api/uploads/image', [
            'file' => UploadedFile::fake()->create('document.pdf', 200, 'application/pdf'),
        ])->assertStatus(422)->assertJsonValidationErrors(['file']);
    }

    public function test_guests_cannot_upload(): void
    {
        $this->postJson('/api/uploads/image', [
            'file' => UploadedFile::fake()->image('x.jpg'),
        ])->assertUnauthorized();
    }

    public function test_a_member_can_upload_a_listing_video(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        $res = $this->postJson('/api/uploads/video', [
            'file' => UploadedFile::fake()->create('clip.mp4', 2000, 'video/mp4'),
        ])->assertCreated()->assertJsonStructure(['url', 'path']);

        Storage::disk('public')->assertExists($res->json('path'));
    }

    public function test_a_non_video_upload_is_rejected(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        $this->postJson('/api/uploads/video', [
            'file' => UploadedFile::fake()->image('photo.jpg'),
        ])->assertStatus(422)->assertJsonValidationErrors(['file']);
    }
}
