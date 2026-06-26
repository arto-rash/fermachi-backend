<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\LegalDocument;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LegalDocumentTest extends TestCase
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

    private function seedDoc(string $slug): void
    {
        foreach (['az', 'en', 'ru'] as $locale) {
            LegalDocument::create([
                'slug' => $slug,
                'locale' => $locale,
                'title' => ucfirst($slug)." ($locale)",
                'body' => "<p>$slug body $locale</p>",
            ]);
        }
    }

    public function test_public_show_returns_three_locales(): void
    {
        $this->seedDoc('terms');

        $this->getJson('/api/legal/terms')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.slug', 'terms')
            ->assertJsonFragment(['locale' => 'az'])
            ->assertJsonFragment(['locale' => 'en'])
            ->assertJsonFragment(['locale' => 'ru']);
    }

    public function test_public_show_rejects_unknown_slug(): void
    {
        $this->getJson('/api/legal/cookies')->assertNotFound();
    }

    public function test_admin_endpoints_require_admin(): void
    {
        // Guest
        $this->getJson('/api/admin/legal')->assertUnauthorized();

        // Member (authenticated, not admin)
        Sanctum::actingAs($this->member);
        $this->getJson('/api/admin/legal')->assertForbidden();
        $this->putJson('/api/admin/legal/terms', ['documents' => []])->assertForbidden();
    }

    public function test_admin_index_falls_back_to_bundled_defaults_when_empty(): void
    {
        // Fresh environment (e.g. prod before the seeder ran): no rows yet.
        $this->assertSame(0, LegalDocument::count());

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/legal')
            ->assertOk()
            ->assertJsonCount(6, 'data') // privacy + terms × az/en/ru
            ->assertJsonFragment(['slug' => 'privacy', 'locale' => 'az'])
            ->assertJsonFragment(['slug' => 'terms', 'locale' => 'en']);
    }

    public function test_admin_can_save_all_locales_as_points(): void
    {
        Sanctum::actingAs($this->admin);

        $payload = ['documents' => [
            'az' => ['title' => 'Şərtlər', 'intro' => '<p>Giriş</p>', 'sections' => [['heading' => 'Hesab', 'body' => '<p>az</p>']]],
            'en' => ['title' => 'Terms', 'intro' => '<p>Intro</p>', 'sections' => [['heading' => 'Accounts', 'body' => '<p>en</p>']]],
            'ru' => ['title' => 'Условия', 'intro' => null, 'sections' => [['heading' => 'Аккаунт', 'body' => '<p>ru</p>']]],
        ]];

        $this->putJson('/api/admin/legal/terms', $payload)
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonFragment(['title' => 'Terms']);

        $en = LegalDocument::where('slug', 'terms')->where('locale', 'en')->first();
        $this->assertSame('Accounts', $en->sections[0]['heading']);
        // The flat body is derived + auto-numbered for the public pages.
        $this->assertStringContainsString('<h2>1. Accounts</h2>', $en->body);
        $this->assertStringContainsString('Intro', $en->body);
        $this->assertSame(3, LegalDocument::where('slug', 'terms')->count());
    }

    public function test_admin_save_strips_dangerous_html(): void
    {
        Sanctum::actingAs($this->admin);

        $dirty = '<p>Hello</p><script>alert(1)</script><a href="https://x.test" onclick="steal()">link</a><img src=x onerror=alert(1)>';
        $section = ['heading' => 'H', 'body' => $dirty];
        $payload = ['documents' => [
            'az' => ['title' => 'T', 'intro' => $dirty, 'sections' => [$section]],
            'en' => ['title' => 'T', 'intro' => null, 'sections' => [$section]],
            'ru' => ['title' => 'T', 'intro' => null, 'sections' => [$section]],
        ]];

        $this->putJson('/api/admin/legal/privacy', $payload)->assertOk();

        $doc = LegalDocument::where('slug', 'privacy')->where('locale', 'en')->first();
        $body = $doc->sections[0]['body'];
        $this->assertStringContainsString('Hello', $body);
        $this->assertStringContainsString('link', $body);
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('onclick', $body);
        $this->assertStringNotContainsString('onerror', $body);
        $this->assertStringNotContainsString('<img', $body);
    }

    public function test_admin_update_requires_sections(): void
    {
        Sanctum::actingAs($this->admin);

        $payload = ['documents' => [
            'az' => ['title' => 'T', 'sections' => []],
            'en' => ['title' => 'T'], // missing sections
            'ru' => ['title' => 'T', 'sections' => []],
        ]];

        $this->putJson('/api/admin/legal/terms', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['documents.en.sections']);
    }
}
