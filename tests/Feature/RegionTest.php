<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Cities;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A member's and a farm's region are one of Azerbaijan's places
 * (config/cities.php), picked from a list. Free text from older app builds is
 * mapped to one, else the place nearest the point.
 */
class RegionTest extends TestCase
{
    use RefreshDatabase;

    public function test_free_text_and_points_become_a_place(): void
    {
        $this->assertSame('lankaran', Cities::resolve('lankaran'));
        $this->assertSame('lankaran', Cities::resolve('Lankaran District'));
        $this->assertSame('lankaran', Cities::resolve('Lənkəran rayonu'));
        $this->assertSame('shaki', Cities::resolve('ŞƏKİ'));
        $this->assertSame('baku', Cities::resolve('г. Баку'));
        // Nothing known in the text: the nearest place to the point (Ganja).
        $this->assertSame('ganja', Cities::resolve('Somewhere', 40.6828, 46.3606));
        $this->assertNull(Cities::resolve('Somewhere'));
        $this->assertNull(Cities::resolve(null, 51.5, -0.12)); // London
    }

    public function test_profile_and_farm_store_a_place_and_label_it(): void
    {
        $this->seed(RoleSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        $this->patchJson('/api/auth/profile', ['region' => 'guba'], ['X-Locale' => 'ru'])->assertOk()
            ->assertJsonPath('data.region', 'guba')
            ->assertJsonPath('data.region_label', 'Губа');

        $this->postJson('/api/farms', ['name' => 'Bağ', 'region' => 'Lankaran District', 'latitude' => 40.68, 'longitude' => 46.36], ['X-Locale' => 'az'])
            ->assertCreated()
            ->assertJsonPath('data.region', 'lankaran')
            ->assertJsonPath('data.region_label', 'Lənkəran');
        // No region sent: the place nearest the pin.
        $this->postJson('/api/farms', ['name' => 'Tarla', 'latitude' => 40.6828, 'longitude' => 46.3606])
            ->assertCreated()->assertJsonPath('data.region', 'ganja');
    }
}
