<?php

namespace Tests\Feature;

use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaginationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
    }

    public function test_listings_honour_per_page_and_expose_pagination_meta(): void
    {
        $provider = User::factory()->create();
        Listing::factory()->count(7)->create([
            'provider_id' => $provider->id,
            'status' => ListingStatus::Available->value,
        ]);

        $this->getJson('/api/listings?per_page=3')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.per_page', 3)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('meta.total', 7)
            ->assertJsonPath('meta.last_page', 3);
    }

    public function test_listings_second_page_returns_the_next_slice(): void
    {
        $provider = User::factory()->create();
        Listing::factory()->count(7)->create([
            'provider_id' => $provider->id,
            'status' => ListingStatus::Available->value,
        ]);

        $this->getJson('/api/listings?per_page=3&page=3')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 3);
    }

    public function test_per_page_is_clamped_to_a_safe_maximum(): void
    {
        $user = User::factory()->create();

        // Member-facing lists cap per_page at 100; an over-large ask is rejected
        // by validation on discovery (1..100), proving the bound is enforced.
        $this->getJson('/api/listings?per_page=9999')
            ->assertStatus(422);
    }

    public function test_notifications_are_paginated_and_keep_the_unread_count(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 5) as $i) {
            $user->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => 'App\\Notifications\\Demo',
                'data' => ['type' => 'demo', 'title' => "Note {$i}", 'body' => 'x'],
                'read_at' => $i === 1 ? now() : null,
            ]);
        }

        $this->actingAs($user)
            ->getJson('/api/notifications?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.per_page', 2)
            ->assertJsonPath('unread_count', 4)
            ->assertJsonStructure(['data' => [['id', 'type', 'title', 'read_at']], 'links', 'meta']);
    }
}
