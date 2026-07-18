<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiteSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->assignRole(UserRole::Admin->value);

        return $u;
    }

    public function test_the_contact_block_is_public_and_has_the_seeded_phone(): void
    {
        // The migration seeded the default; without it the controller defaults apply.
        $this->getJson('/api/settings/contact')
            ->assertOk()
            ->assertJsonPath('data.phone', '+994 99 805 55 10');
    }

    public function test_an_admin_can_edit_contact_and_add_social_links(): void
    {
        Sanctum::actingAs($this->admin());

        $this->putJson('/api/admin/settings/contact', [
            'phone' => '+994 50 111 22 33',
            'email' => 'hello@fermachi.com',
            'whatsapp' => null,
            'address' => 'Gəncə',
            'socials' => [
                ['platform' => 'instagram', 'url' => 'instagram.com/fermachi'],
                ['platform' => 'facebook', 'url' => 'https://facebook.com/fermachi'],
            ],
        ])->assertOk();

        $res = $this->getJson('/api/settings/contact')->assertOk();
        $res->assertJsonPath('data.phone', '+994 50 111 22 33');
        $res->assertJsonPath('data.address', 'Gəncə');
        // Bare handle is normalized to a real URL.
        $res->assertJsonPath('data.socials.0.url', 'https://instagram.com/fermachi');
        $res->assertJsonPath('data.socials.1.url', 'https://facebook.com/fermachi');
    }

    public function test_a_blank_social_url_is_dropped(): void
    {
        Sanctum::actingAs($this->admin());

        $this->putJson('/api/admin/settings/contact', [
            'phone' => '+994 99 805 55 10',
            'socials' => [
                ['platform' => 'instagram', 'url' => '  '],
                ['platform' => 'telegram', 'url' => 't.me/fermachi'],
            ],
        ])->assertOk();

        $socials = $this->getJson('/api/settings/contact')->json('data.socials');
        $this->assertCount(1, $socials);
        $this->assertSame('telegram', $socials[0]['platform']);
    }

    public function test_an_unknown_social_platform_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->putJson('/api/admin/settings/contact', [
            'socials' => [['platform' => 'myspace', 'url' => 'x.com']],
        ])->assertStatus(422)->assertJsonValidationErrors('socials.0.platform');
    }

    public function test_a_member_cannot_edit_contact(): void
    {
        $u = User::factory()->create();
        $u->assignRole(UserRole::Member->value);
        Sanctum::actingAs($u);

        $this->putJson('/api/admin/settings/contact', ['socials' => []])->assertForbidden();
    }
}
