<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Setting;
use App\Models\TractorService;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tractor jobs, phase 1 (FLOWS.md "Traktor işi"): account types and their
 * approval state, the 16 works with reference prices, tractor fleet details
 * with per-work rates, and operator profiles.
 */
class TractorFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        $this->member = User::factory()->create(['is_farmer' => true]);
        $this->member->assignRole(UserRole::Member->value);
    }

    public function test_the_twenty_five_works_are_seeded_under_their_roots_with_sheet_prices(): void
    {
        $this->assertSame(25, TractorService::count());
        $sum = Category::where('slug', 'primary-ploughing')->firstOrFail();
        $this->assertSame('plowing', $sum->parent->slug);
        $this->assertSame('70.00', $sum->tractorServiceRow()->reference_price_per_ha);
        $this->assertSame('soil-cultivation', Category::where('slug', 'ridging')->firstOrFail()->parent->slug);
        $this->assertEquals(1.0, Setting::getValue('tractor.fuel_price_per_l'));

        $this->getJson('/api/tractor-services')->assertOk()
            ->assertJsonCount(25, 'data')
            ->assertJsonPath('data.0.slug', 'primary-ploughing')
            ->assertJsonPath('data.0.reference_price_per_ha', 70)
            ->assertJsonPath('data.0.fuel_l_per_ha', 35)
            ->assertJsonPath('commission_rate', 0.1);
    }

    public function test_account_types_can_be_switched_but_never_all_off(): void
    {
        Sanctum::actingAs($this->member);

        $this->patchJson('/api/auth/profile', ['is_operator' => true])->assertOk()
            ->assertJsonPath('data.is_operator', true)
            ->assertJsonPath('data.operator_status', 'none');

        $this->patchJson('/api/auth/profile', ['is_farmer' => false, 'is_operator' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('is_farmer');
    }

    public function test_owner_submits_company_for_review(): void
    {
        Sanctum::actingAs($this->member);

        $this->putJson('/api/owner-profile', ['kind' => 'company', 'business_name' => 'Aqro Park MMC', 'drives_self' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('voen');

        $this->putJson('/api/owner-profile', ['kind' => 'company', 'business_name' => 'Aqro Park MMC', 'voen' => '1234567891', 'drives_self' => false])->assertOk()
            ->assertJsonPath('data.is_tractor_owner', true)
            ->assertJsonPath('data.owner_status', 'pending')
            ->assertJsonPath('data.owner_profile.kind', 'company')
            ->assertJsonPath('data.owner_profile.voen', '1234567891')
            // A fleet company that doesn't drive leaves the operator side alone.
            ->assertJsonPath('data.is_operator', false);
        $this->assertFalse($this->member->fresh()->isApprovedOwner());
        // The supplier profile is not touched any more.
        $this->assertNull($this->member->fresh()->sellerProfile);
    }

    public function test_a_person_without_a_voen_applies_with_fin_and_id_card(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->member);

        $this->putJson('/api/owner-profile', ['kind' => 'person', 'fin' => '5HK2L7P', 'drives_self' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('id_document');
        $this->putJson('/api/owner-profile', ['kind' => 'person', 'fin' => '12', 'drives_self' => false, 'id_document' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors('fin');

        $id = $this->postJson('/api/uploads/document', ['file' => UploadedFile::fake()->image('id.jpg')])->assertCreated()->json('path');
        $this->assertStringStartsWith('docs/'.$this->member->id.'/', $id);
        Storage::disk('local')->assertExists($id);

        $this->putJson('/api/owner-profile', ['kind' => 'person', 'fin' => '5hk2l7p', 'drives_self' => false, 'id_document' => $id])->assertOk()
            ->assertJsonPath('data.owner_status', 'pending')
            ->assertJsonPath('data.owner_profile.kind', 'person')
            ->assertJsonPath('data.owner_profile.fin', '•••••7P')
            ->assertJsonPath('data.owner_profile.has_id_document', true);
        $this->assertSame('5HK2L7P', $this->member->ownerProfile()->value('fin'));
    }

    public function test_documents_must_be_your_own_uploads(): void
    {
        Storage::fake('local');
        $other = User::factory()->create();
        Sanctum::actingAs($this->member);

        $this->putJson('/api/owner-profile', [
            'kind' => 'person', 'fin' => '5HK2L7P', 'drives_self' => false, 'id_document' => 'docs/'.$other->id.'/id.jpg',
        ])->assertUnprocessable()->assertJsonValidationErrors('id_document');
    }

    public function test_an_owner_who_drives_sends_the_licence_on_the_same_form(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->member);
        $this->member->forceFill(['home_lat' => 40.68, 'home_lng' => 46.36])->save();

        $this->putJson('/api/owner-profile', ['kind' => 'company', 'business_name' => 'Kənd', 'voen' => '1234567891', 'drives_self' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('licence_document');

        $licence = $this->postJson('/api/uploads/document', ['file' => UploadedFile::fake()->image('licence.jpg')])->json('path');
        $body = ['kind' => 'company', 'business_name' => 'Kənd', 'voen' => '1234567891', 'drives_self' => true, 'licence_document' => $licence];
        // The licence number is asked for too: ops can't approve without it.
        $this->putJson('/api/owner-profile', $body)->assertUnprocessable()->assertJsonValidationErrors('licence_number');
        $this->putJson('/api/owner-profile', $body + ['licence_number' => ' AB 123456 '])->assertOk()
            ->assertJsonPath('data.owner_status', 'pending')
            ->assertJsonPath('data.is_operator', true)
            ->assertJsonPath('data.operator_status', 'pending')
            ->assertJsonPath('data.owner_profile.drives_self', true);

        $profile = $this->member->fresh()->operatorProfile;
        $this->assertSame($licence, $profile->licence_document_path);
        $this->assertSame('AB 123456', $profile->licence_number);
        $this->assertEquals(40.68, (float) $profile->home_lat);
        $this->assertSame(['tractor'], $profile->machineTypes->pluck('slug')->all());
    }

    public function test_operator_profile_needs_a_licence_and_machine_types(): void
    {
        Sanctum::actingAs($this->member);
        $tractor = Category::where('slug', 'tractor')->value('id');
        $plowing = Category::where('slug', 'plowing')->value('id');

        $this->putJson('/api/operator-profile', ['machine_type_ids' => [$tractor]])
            ->assertUnprocessable()->assertJsonValidationErrors('licence_number');
        $this->putJson('/api/operator-profile', ['machine_type_ids' => [$tractor], 'licence_number' => 'AB 123456'])
            ->assertUnprocessable()->assertJsonValidationErrors('licence_document');

        $this->putJson('/api/operator-profile', [
            'licence_number' => ' AB 123456 ',
            'licence_photo_url' => 'https://cdn.test/licence.jpg',
            'experience_years' => 6,
            'radius_km' => 40,
            // A service is not a machine type and is dropped.
            'machine_type_ids' => [$tractor, $plowing],
        ])->assertOk()
            ->assertJsonPath('data.machine_type_ids', [$tractor])
            ->assertJsonPath('data.radius_km', 40)
            ->assertJsonPath('user.operator_status', 'pending');

        $this->getJson('/api/operator-profile')->assertOk()->assertJsonPath('data.experience_years', 6)
            ->assertJsonPath('data.licence_number', 'AB 123456');
    }

    public function test_tractor_keeps_details_and_per_work_rates(): void
    {
        Sanctum::actingAs($this->member);
        $this->member->update(['home_lat' => 40.68, 'home_lng' => 46.36]);
        $tractor = Category::where('slug', 'tractor')->value('id');
        $sum = Category::where('slug', 'primary-ploughing')->value('id');
        $agronomy = Category::where('slug', 'agronomy')->value('id');

        $id = $this->postJson('/api/equipment', [
            'name' => 'MTZ-82', 'category_id' => $tractor, 'make' => 'Belarus', 'model' => '82.1',
            'texpasport' => 'docs/'.$this->member->id.'/texpasport.pdf',
            'year' => 2019, 'horsepower' => 81, 'plate_number' => '10-AB-123', 'service_radius_km' => 35,
            'services' => [
                ['category_id' => $sum, 'price_per_ha' => 70, 'ha_per_day' => 8],
                // A tractor can't do agronomy: dropped.
                ['category_id' => $agronomy, 'price_per_ha' => 10],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.horsepower', 81)
            ->assertJsonPath('data.service_radius_km', 35)
            // No base given: it works from the owner's home.
            ->assertJsonPath('data.base_lat', 40.68)
            ->assertJsonCount(1, 'data.services')
            ->assertJsonPath('data.services.0.price_per_ha', 70)
            // A new tractor waits for an admin's check.
            ->assertJsonPath('data.approval_status', 'pending')
            ->json('data.id');
        $this->assertFalse($this->member->fresh()->hasEquipmentForCategory(Category::find($sum)));
        Equipment::find($id)->forceFill(['approval_status' => Equipment::APPROVED])->save();

        // A machine set up for şum covers a plowing request, and vice versa.
        $user = $this->member->fresh();
        $this->assertTrue($user->hasEquipmentForCategory(Category::where('slug', 'plowing')->first()));
        $this->assertTrue($user->hasEquipmentForCategory(Category::find($sum)));
        $this->assertFalse($user->hasEquipmentForCategory(Category::where('slug', 'harrow')->first()));

        // The older bare function list still works for clients not yet updated.
        $this->putJson("/api/equipment/{$id}", ['name' => 'MTZ-82', 'category_id' => $tractor,
            'function_ids' => [Category::where('slug', 'harrowing')->value('id')]])->assertOk();
        $this->assertTrue($user->fresh()->hasEquipmentForCategory(Category::where('slug', 'harrow')->first()));
        $this->assertSame(1, Equipment::count());
    }
}
