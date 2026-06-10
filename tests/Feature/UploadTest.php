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
}
