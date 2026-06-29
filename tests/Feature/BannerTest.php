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
}
