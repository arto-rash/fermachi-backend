<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Banner;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BannerTest extends TestCase
{
    use RefreshDatabase;

    protected User $member;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        $this->member = User::factory()->create();
        $this->member->assignRole(UserRole::Member->value);

        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
    }

    public function test_public_index_returns_only_active_banners_in_order(): void
    {
        Banner::factory()->create(['title' => 'Second', 'sort_order' => 2]);
        Banner::factory()->create(['title' => 'First', 'sort_order' => 1]);
        Banner::factory()->inactive()->create(['title' => 'Hidden']);

        $this->getJson('/api/banners')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.title', 'First')
            ->assertJsonPath('data.1.title', 'Second');
    }

    public function test_public_index_is_empty_when_no_active_banners(): void
    {
        Banner::factory()->inactive()->create();

        $this->getJson('/api/banners')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_admin_endpoints_require_admin(): void
    {
        $this->getJson('/api/admin/banners')->assertUnauthorized();

        Sanctum::actingAs($this->member);
        $this->getJson('/api/admin/banners')->assertForbidden();
        $this->postJson('/api/admin/banners', [])->assertForbidden();
    }

    public function test_admin_can_create_update_and_delete_a_banner(): void
    {
        Sanctum::actingAs($this->admin);

        $id = $this->postJson('/api/admin/banners', [
            'title' => 'Yaz kampaniyası',
            'image_url' => 'https://cdn.test/banner.jpg',
            'link_url' => '/discover',
        ])->assertCreated()
            ->assertJsonPath('data.is_active', true)
            ->json('data.id');

        $this->assertDatabaseHas('banners', ['id' => $id, 'title' => 'Yaz kampaniyası']);

        $this->patchJson("/api/admin/banners/$id", ['is_active' => false, 'title' => 'Updated'])
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.title', 'Updated');

        $this->deleteJson("/api/admin/banners/$id")->assertNoContent();
        $this->assertDatabaseMissing('banners', ['id' => $id]);
    }

    public function test_create_requires_an_image(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson('/api/admin/banners', ['title' => 'No image'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['image_url']);
    }

    public function test_admin_index_includes_inactive_banners(): void
    {
        Banner::factory()->create();
        Banner::factory()->inactive()->create();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/banners')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_a_banner_carries_its_own_proportions(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Admin->value);
        Sanctum::actingAs($admin);

        // The slot follows the picture, so the uploader records its size.
        $id = $this->postJson('/api/admin/banners', [
            'image_url' => 'https://cdn.test/banner.jpg',
            'image_width' => 1600,
            'image_height' => 900,
        ])->assertCreated()->json('data.id');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/banners')
            ->assertOk()
            ->assertJsonPath('data.0.image_width', 1600)
            ->assertJsonPath('data.0.image_height', 900);

        // Optional: a banner from before this still works, shape unknown.
        Sanctum::actingAs($admin);
        $plain = $this->postJson('/api/admin/banners', ['image_url' => 'https://cdn.test/old.jpg'])
            ->assertCreated();
        $this->assertNull($plain->json('data.image_width'));

        $this->patchJson("/api/admin/banners/{$id}", ['image_width' => 0])->assertStatus(422);
    }

    public function test_a_crop_is_stored_as_numbers_so_it_can_be_reopened(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Admin->value);
        Sanctum::actingAs($admin);

        $id = $this->postJson('/api/admin/banners', [
            'image_url' => 'https://cdn.test/original.jpg',
            'image_width' => 1600,
            'image_height' => 900,
            'crop_x' => 0,
            'crop_y' => 0.158,
            'crop_w' => 1,
            'crop_h' => 0.684,
        ])->assertCreated()->json('data.id');

        // The original is untouched and the crop travels beside it, so any
        // client can render the rectangle and the editor can resume from it.
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/banners')
            ->assertOk()
            ->assertJsonPath('data.0.image_url', 'https://cdn.test/original.jpg')
            ->assertJsonPath('data.0.crop.y', 0.158)
            ->assertJsonPath('data.0.crop.h', 0.684);

        // Reframing is new numbers against the same file, never a new upload.
        Sanctum::actingAs($admin);
        $this->patchJson("/api/admin/banners/{$id}", ['crop_y' => 0, 'crop_h' => 1])
            ->assertOk()
            // JSON does not distinguish 1 from 1.0; both parse as the same number.
            ->assertJsonPath('data.crop.h', 1)
            ->assertJsonPath('data.image_url', 'https://cdn.test/original.jpg');

        // A banner with no crop says so rather than inventing one.
        $plain = $this->postJson('/api/admin/banners', ['image_url' => 'https://cdn.test/b.jpg'])
            ->assertCreated();
        $this->assertNull($plain->json('data.crop'));

        $this->patchJson("/api/admin/banners/{$id}", ['crop_w' => 2])->assertStatus(422);
    }

    public function test_the_title_overlay_can_be_turned_off_for_designed_artwork(): void
    {
        Sanctum::actingAs($this->admin);

        // On by default, so banners from before the flag look the same.
        $id = $this->postJson('/api/admin/banners', [
            'title' => 'Hərrac başlayır',
            'image_url' => 'https://cdn.test/designed.jpg',
        ])->assertCreated()
            ->assertJsonPath('data.show_title', true)
            ->json('data.id');

        $this->patchJson("/api/admin/banners/{$id}", ['show_title' => false])
            ->assertOk()
            ->assertJsonPath('data.show_title', false);

        // The title stays: the clients still use it as alt text.
        $this->getJson('/api/banners')
            ->assertOk()
            ->assertJsonPath('data.0.show_title', false)
            ->assertJsonPath('data.0.title', 'Hərrac başlayır');

        $this->patchJson("/api/admin/banners/{$id}", ['show_title' => 'maybe'])->assertStatus(422);
    }
}
