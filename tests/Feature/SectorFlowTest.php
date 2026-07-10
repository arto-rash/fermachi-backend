<?php

namespace Tests\Feature;

use App\Models\Sector;
use App\Models\User;
use Database\Seeders\SectorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SectorFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SectorSeeder::class);
    }

    public function test_sectors_are_publicly_listed(): void
    {
        $this->getJson('/api/sectors')
            ->assertOk()
            ->assertJsonCount(13, 'data')
            ->assertJsonStructure(['data' => [['id', 'slug', 'name', 'icon']]])
            ->assertJsonPath('data.0.slug', 'crop-production');
    }

    public function test_a_farm_can_be_created_with_sectors(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $ids = Sector::whereIn('slug', ['crop-production', 'dairy'])->pluck('id')->all();

        $response = $this->postJson('/api/farms', [
            'name' => 'Test Təsərrüfatı',
            'latitude' => 40.4093,
            'longitude' => 49.8671,
            'region' => 'Şəki',
            'sector_ids' => $ids,
        ]);

        $response->assertCreated()
            ->assertJsonCount(2, 'data.sectors')
            ->assertJsonPath('data.name', 'Test Təsərrüfatı');

        $this->assertDatabaseCount('farm_sector', 2);
    }

    public function test_unknown_sector_id_is_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/farms', [
            'name' => 'Bad',
            'latitude' => 40.4,
            'longitude' => 49.8,
            'sector_ids' => [999999],
        ])->assertStatus(422)->assertJsonValidationErrors('sector_ids.0');
    }

    public function test_a_farm_can_be_created_without_sectors(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/farms', [
            'name' => 'No Sectors',
            'latitude' => 40.4,
            'longitude' => 49.8,
        ])->assertCreated()->assertJsonCount(0, 'data.sectors');
    }
}
