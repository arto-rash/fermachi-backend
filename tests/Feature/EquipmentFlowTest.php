<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Equipment registry + capability gating: only owners of matching machinery may
 * claim a category's open request, and only they hear about a nearby one.
 */
class EquipmentFlowTest extends TestCase
{
    use RefreshDatabase;

    protected User $customer;

    protected Category $tractor;

    protected Category $drone;

    protected Category $plowing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);

        $this->customer = User::factory()->create(['home_lat' => 40.40, 'home_lng' => 49.86]);
        $this->customer->assignRole(UserRole::Member->value);

        $this->tractor = Category::where('slug', 'tractor')->firstOrFail();
        $this->drone = Category::where('slug', 'drone')->firstOrFail();
        $this->plowing = Category::where('slug', 'plowing')->firstOrFail();
    }

    /** Post a tractor open request near the customer and return its id. */
    protected function postTractorRequest(): int
    {
        Sanctum::actingAs($this->customer);

        return (int) $this->postJson('/api/bookings', [
            'category_id' => $this->tractor->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'location_lat' => 40.40,
            'location_lng' => 49.86,
        ])->assertCreated()->json('data.id');
    }

    public function test_user_can_register_equipment_with_functions(): void
    {
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        $res = $this->postJson('/api/equipment', [
            'name' => 'MTZ Belarus 1221.3',
            'serial_number' => 'MTZ-1221-0007',
            'category_id' => $this->tractor->id,
            'texpasport' => 'docs/'.$user->id.'/texpasport.pdf',
            'function_ids' => [$this->plowing->id],
        ])->assertCreated();

        $res->assertJsonPath('data.type_slug', 'tractor')
            ->assertJsonPath('data.serial_number', 'MTZ-1221-0007')
            ->assertJsonPath('data.tracking_status', 'coming_soon')
            ->assertJsonPath('data.functions.0.slug', 'plowing');

        $this->getJson('/api/equipment')->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseHas('equipment', ['user_id' => $user->id, 'serial_number' => 'MTZ-1221-0007']);
    }

    public function test_only_service_categories_are_kept_as_functions(): void
    {
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        // drone is a rental category, not a service — it must not stick as a function.
        $res = $this->postJson('/api/equipment', [
            'name' => 'Tractor',
            'category_id' => $this->tractor->id,
            'texpasport' => 'docs/'.$user->id.'/texpasport.pdf',
            'function_ids' => [$this->plowing->id, $this->drone->id],
        ])->assertCreated();

        $this->assertEquals([$this->plowing->id], $res->json('data.function_ids'));
    }

    public function test_functions_are_limited_to_what_the_equipment_type_supports(): void
    {
        $user = User::factory()->create();
        $user->assignRole(UserRole::Member->value);
        Sanctum::actingAs($user);

        $agronomy = Category::where('slug', 'agronomy')->firstOrFail();

        // A tractor can plow, but it can't give agronomy advice — that function
        // is dropped even though it's a valid service category.
        $res = $this->postJson('/api/equipment', [
            'name' => 'Tractor',
            'category_id' => $this->tractor->id,
            'texpasport' => 'docs/'.$user->id.'/texpasport.pdf',
            'function_ids' => [$this->plowing->id, $agronomy->id],
        ])->assertCreated();

        $this->assertEquals([$this->plowing->id], $res->json('data.function_ids'));
    }

    public function test_user_without_matching_equipment_cannot_claim_a_tractor_job(): void
    {
        $bookingId = $this->postTractorRequest();

        $stranger = User::factory()->create();
        $stranger->assignRole(UserRole::Member->value);
        Sanctum::actingAs($stranger);

        // No tractor, no listing → blocked.
        $this->patchJson("/api/bookings/$bookingId/claim")->assertForbidden();

        // Register a tractor → now allowed.
        $stranger->equipment()->forceCreate(['approval_status' => 'approved', 'category_id' => $this->tractor->id, 'name' => 'Tractor']);

        $this->patchJson("/api/bookings/$bookingId/claim")
            ->assertOk()
            ->assertJsonPath('data.status', BookingStatus::Accepted->value)
            ->assertJsonPath('data.provider.id', $stranger->id);
    }

    public function test_service_job_requires_equipment_that_lists_that_function(): void
    {
        Sanctum::actingAs($this->customer);
        $bookingId = (int) $this->postJson('/api/bookings', [
            'category_id' => $this->plowing->id,
            'scheduled_for' => now()->addDays(2)->toIso8601String(),
            'location_lat' => 40.40,
            'location_lng' => 49.86,
        ])->assertCreated()->json('data.id');

        // A tractor that does NOT list plowing can't take a plowing job.
        $noPlow = User::factory()->create();
        $noPlow->assignRole(UserRole::Member->value);
        $noPlow->equipment()->forceCreate(['approval_status' => 'approved', 'category_id' => $this->tractor->id, 'name' => 'Tractor']);
        Sanctum::actingAs($noPlow);
        $this->patchJson("/api/bookings/$bookingId/claim")->assertForbidden();

        // A tractor that lists plowing as a function can.
        $canPlow = User::factory()->create();
        $canPlow->assignRole(UserRole::Member->value);
        $eq = $canPlow->equipment()->forceCreate(['approval_status' => 'approved', 'category_id' => $this->tractor->id, 'name' => 'Tractor']);
        $eq->functions()->sync([$this->plowing->id]);
        Sanctum::actingAs($canPlow);
        $this->patchJson("/api/bookings/$bookingId/claim")->assertOk();
    }

    public function test_only_matching_equipment_owners_nearby_are_notified(): void
    {
        // A nearby tractor owner — should hear about a tractor request.
        $tractorOwner = User::factory()->create(['home_lat' => 40.41, 'home_lng' => 49.87]);
        $tractorOwner->assignRole(UserRole::Member->value);
        $tractorOwner->equipment()->forceCreate(['approval_status' => 'approved', 'category_id' => $this->tractor->id, 'name' => 'Tractor']);

        // A nearby drone owner — should NOT hear about a tractor request.
        $droneOwner = User::factory()->create(['home_lat' => 40.41, 'home_lng' => 49.87]);
        $droneOwner->assignRole(UserRole::Member->value);
        $droneOwner->equipment()->create(['category_id' => $this->drone->id, 'name' => 'Drone']);

        $this->postTractorRequest();

        $this->assertEquals(1, $tractorOwner->fresh()->notifications()->count());
        $this->assertEquals(0, $droneOwner->fresh()->notifications()->count());
    }

    public function test_users_only_manage_their_own_equipment(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole(UserRole::Member->value);
        $equipment = $owner->equipment()->forceCreate(['approval_status' => 'approved', 'category_id' => $this->tractor->id, 'name' => 'Tractor']);

        $other = User::factory()->create();
        $other->assignRole(UserRole::Member->value);
        Sanctum::actingAs($other);

        $this->getJson("/api/equipment/{$equipment->id}")->assertForbidden();
        $this->putJson("/api/equipment/{$equipment->id}", ['name' => 'Hijacked'])->assertForbidden();
        $this->deleteJson("/api/equipment/{$equipment->id}")->assertForbidden();

        // The owner can update + delete their own.
        Sanctum::actingAs($owner);
        $this->putJson("/api/equipment/{$equipment->id}", ['name' => 'Renamed Tractor'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed Tractor');
        $this->deleteJson("/api/equipment/{$equipment->id}")->assertNoContent();
        $this->assertDatabaseMissing('equipment', ['id' => $equipment->id]);
    }
}
