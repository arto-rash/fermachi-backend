<?php

namespace Tests\Feature;

use App\Enums\TractorStatus;
use App\Enums\UserRole;
use App\Models\Service;
use App\Models\Tractor;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TractorDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
    }

    public function test_only_available_tractors_are_returned(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole(UserRole::Owner->value);

        Tractor::factory()->create([
            'owner_id' => $owner->id,
            'status' => TractorStatus::Available->value,
            'current_lat' => 40.4093,
            'current_lng' => 49.8671,
        ]);
        Tractor::factory()->create([
            'owner_id' => $owner->id,
            'status' => TractorStatus::Maintenance->value,
            'current_lat' => 40.4093,
            'current_lng' => 49.8671,
        ]);

        $this->getJson('/api/tractors')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_radius_filter_excludes_far_tractors(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole(UserRole::Owner->value);

        // Near Baku
        Tractor::factory()->create([
            'owner_id' => $owner->id,
            'status' => TractorStatus::Available->value,
            'current_lat' => 40.4093,
            'current_lng' => 49.8671,
        ]);

        // Far away (London)
        Tractor::factory()->create([
            'owner_id' => $owner->id,
            'status' => TractorStatus::Available->value,
            'current_lat' => 51.5,
            'current_lng' => -0.12,
        ]);

        $response = $this->getJson('/api/tractors?lat=40.4093&lng=49.8671&radius_km=50');

        $response->assertOk();
        $this->assertEquals(1, count($response->json('data')));
    }

    public function test_service_filter(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole(UserRole::Owner->value);

        $service = Service::where('slug', 'plowing')->first();

        $matching = Tractor::factory()->create(['owner_id' => $owner->id, 'status' => TractorStatus::Available->value]);
        $matching->services()->attach($service->id);

        Tractor::factory()->create(['owner_id' => $owner->id, 'status' => TractorStatus::Available->value]);

        $this->getJson("/api/tractors?service_id={$service->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }
}
