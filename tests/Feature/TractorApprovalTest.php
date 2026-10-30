<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AdminActionLog;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\OperatorProfile;
use App\Models\TractorService;
use App\Models\User;
use App\Notifications\TractorAccountNotification;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Every tractor is checked by an admin (FLOWS.md "Traktor işi" → Tractor
 * approval): the owner sends its texpasport, only an approved tractor takes
 * jobs, and changing what identifies it sends it back. Also the admin's edits
 * of accounts and tractors, and nearby following a rayon change.
 */
class TractorApprovalTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected User $farmer;

    protected User $owner;

    protected int $type;

    protected int $sum;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        config(['marketplace.tractor.enabled' => true]);
        Notification::fake();
        Storage::fake('local');

        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
        $this->type = (int) Category::where('slug', 'tractor')->value('id');
        $this->sum = (int) Category::where('slug', 'primary-ploughing')->value('id');
        TractorService::where('category_id', $this->sum)->update(['reference_price_per_ha' => 64]);
        $this->farmer = $this->member();
        Farm::factory()->create(['user_id' => $this->farmer->id, 'latitude' => 40.6828, 'longitude' => 46.3606, 'size_hectares' => 12.5]);
        $this->owner = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved', 'home_lat' => 40.70, 'home_lng' => 46.40]);
    }

    private function member(array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['phone_verified_at' => now()]);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    private function texpasport(User $u): string
    {
        return UploadedFile::fake()->create('texpasport.pdf', 40, 'application/pdf')->store('docs/'.$u->id, 'local');
    }

    /** The owner adds a tractor through the app, texpasport and all. */
    private function addTractor(array $extra = []): Equipment
    {
        Sanctum::actingAs($this->owner);
        $id = $this->postJson('/api/equipment', $extra + [
            'name' => 'MTZ-82', 'category_id' => $this->type, 'make' => 'Belarus', 'model' => '82.1', 'plate_number' => '10-AB-123',
            'texpasport' => $this->texpasport($this->owner),
            'base_lat' => 40.70, 'base_lng' => 46.40, 'service_radius_km' => 50,
            'services' => [['category_id' => $this->sum, 'price_per_ha' => 64]],
        ])->assertCreated()
            ->assertJsonPath('data.approval_status', 'pending')
            ->assertJsonPath('data.has_texpasport', true)
            ->json('data.id');

        return Equipment::findOrFail($id);
    }

    private function job(): Booking
    {
        Sanctum::actingAs($this->farmer);
        $id = $this->postJson('/api/tractor-jobs', [
            'category_id' => $this->sum,
            'farm_id' => Farm::where('user_id', $this->farmer->id)->value('id'),
            'window_start' => now('Asia/Baku')->addDays(30)->toDateString(),
            'window_end' => now('Asia/Baku')->addDays(40)->toDateString(),
        ])->assertCreated()->json('data.id');

        return Booking::findOrFail($id);
    }

    public function test_a_tractor_needs_its_texpasport_from_the_owners_own_files(): void
    {
        Sanctum::actingAs($this->owner);
        $body = ['name' => 'MTZ-82', 'category_id' => $this->type];
        $this->postJson('/api/equipment', $body)->assertUnprocessable()->assertJsonValidationErrors('texpasport');
        $this->postJson('/api/equipment', $body + ['texpasport' => 'docs/999999/x.pdf'])->assertUnprocessable()->assertJsonValidationErrors('texpasport');
        // Other machines aren't reviewed.
        $this->postJson('/api/equipment', ['name' => 'Agras', 'category_id' => Category::where('slug', 'drone')->value('id')])
            ->assertCreated()->assertJsonPath('data.approval_status', 'approved');
        // Approval can't be sent by the owner.
        $id = $this->postJson('/api/equipment', $body + ['texpasport' => $this->texpasport($this->owner), 'approval_status' => 'approved'])
            ->assertCreated()->assertJsonPath('data.approval_status', 'pending')->json('data.id');
        // Editing without a new texpasport is fine.
        $this->putJson("/api/equipment/{$id}", ['name' => 'MTZ-82.1', 'category_id' => $this->type])->assertOk()
            ->assertJsonPath('data.has_texpasport', true);
    }

    public function test_the_texpasport_back_side_is_kept_and_the_admin_can_open_it(): void
    {
        $tractor = $this->addTractor(['texpasport_back' => $this->texpasport($this->owner)]);
        $this->assertNotNull($tractor->texpasport_back_path);
        $this->getJson("/api/equipment/{$tractor->id}")->assertJsonPath('data.has_texpasport_back', true);
        // Only the owner's own files.
        $this->putJson("/api/equipment/{$tractor->id}", ['name' => 'MTZ-82', 'category_id' => $this->type, 'texpasport_back' => 'docs/999999/x.pdf'])
            ->assertUnprocessable()->assertJsonValidationErrors('texpasport_back');

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/tractor/approvals?type=tractor')->assertJsonPath('data.0.tractor_list.0.has_texpasport_back', true);
        $url = $this->getJson("/api/admin/equipment/{$tractor->id}/texpasport?side=back")->assertOk()->json('url');
        $this->assertStringContainsString($tractor->texpasport_back_path, $url);
        $this->assertSame('texpasport_back', AdminActionLog::sole()->meta['document']);
    }

    public function test_a_new_back_side_sends_an_approved_tractor_back_for_review(): void
    {
        $tractor = $this->addTractor();
        $tractor->forceFill(['approval_status' => Equipment::APPROVED])->save();
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/equipment/{$tractor->id}", ['name' => 'MTZ-82', 'category_id' => $this->type, 'texpasport_back' => $this->texpasport($this->owner)])
            ->assertOk()->assertJsonPath('data.approval_status', 'pending')->assertJsonPath('data.has_texpasport_back', true);
    }

    public function test_a_pending_tractor_cannot_take_a_job_until_an_admin_approves_it(): void
    {
        $tractor = $this->addTractor();
        $job = $this->job();

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/tractor-jobs/nearby')->assertOk()
            ->assertJsonPath('data.0.can_take', false)
            ->assertJsonPath('data.0.cannot_take_reason', 'tractor_pending');
        $this->getJson("/api/bookings/{$job->id}")->assertJsonPath('data.cannot_take_reason', 'tractor_pending');
        $this->postJson("/api/tractor-jobs/{$job->id}/take")->assertUnprocessable();

        // The admin sees it waiting, opens the texpasport and approves.
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/inbox/counts')->assertJsonPath('data.approvals_pending', 1);
        $this->getJson('/api/admin/tractor/approvals?type=tractor')->assertOk()
            ->assertJsonPath('data.0.user.id', $this->owner->id)
            ->assertJsonPath('data.0.tractor_list.0.approval_status', 'pending')
            ->assertJsonPath('data.0.tractor_list.0.has_texpasport', true)
            ->assertJsonPath('data.0.owner.tractors_pending', 1);
        $this->getJson('/api/admin/tractor/approvals?type=owner')->assertJsonCount(0, 'data');
        $url = $this->getJson("/api/admin/equipment/{$tractor->id}/texpasport")->assertOk()->json('url');
        $this->assertStringContainsString($tractor->texpasport_path, $url);
        $log = AdminActionLog::sole();
        $this->assertSame('user.document_viewed', $log->action->value);
        $this->assertSame('texpasport', $log->meta['document']);
        $this->patchJson("/api/admin/equipment/{$tractor->id}/approve")->assertOk()->assertJsonPath('data.approval_status', 'approved');
        Notification::assertSentTo($this->owner, TractorAccountNotification::class, fn ($n) => $n->type === 'equipment_approved');
        $this->assertTrue(AdminActionLog::where('action', 'equipment.approved')->where('subject_id', $tractor->id)->exists());
        $this->getJson('/api/admin/inbox/counts')->assertJsonPath('data.approvals_pending', 0);

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/tractor-jobs/nearby')->assertJsonPath('data.0.can_take', true);
        $this->postJson("/api/tractor-jobs/{$job->id}/take")->assertOk();
    }

    public function test_no_tractor_at_all_still_reads_no_tractor(): void
    {
        $this->job();
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/tractor-jobs/nearby')->assertJsonPath('data.0.cannot_take_reason', 'no_tractor');
    }

    public function test_a_rejection_needs_a_reason_and_a_key_change_sends_it_back(): void
    {
        $tractor = $this->addTractor();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/equipment/{$tractor->id}/reject")->assertUnprocessable();
        $this->patchJson("/api/admin/equipment/{$tractor->id}/reject", ['reason' => 'Texpasport oxunmur'])->assertOk()
            ->assertJsonPath('data.approval_status', 'rejected')
            ->assertJsonPath('data.approval_reason', 'Texpasport oxunmur');
        Notification::assertSentTo($this->owner, TractorAccountNotification::class, fn ($n) => $n->type === 'equipment_rejected' && $n->reason === 'Texpasport oxunmur');
        $this->patchJson("/api/admin/equipment/{$tractor->id}/approve")->assertOk();

        Sanctum::actingAs($this->owner);
        $body = ['name' => 'MTZ-82', 'category_id' => $this->type, 'make' => 'Belarus', 'model' => '82.1', 'plate_number' => '10-AB-123'];
        // Same details, another radius: still approved.
        $this->putJson("/api/equipment/{$tractor->id}", $body + ['service_radius_km' => 40])->assertJsonPath('data.approval_status', 'approved');
        // A new plate: back to the admin.
        $this->putJson("/api/equipment/{$tractor->id}", ['plate_number' => '10-ZZ-999'] + $body)
            ->assertJsonPath('data.approval_status', 'pending')
            ->assertJsonPath('data.approval_reason', null);
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/equipment/{$tractor->id}/approve")->assertOk();
        // A new texpasport too.
        Sanctum::actingAs($this->owner);
        $this->putJson("/api/equipment/{$tractor->id}", ['plate_number' => '10-ZZ-999', 'texpasport' => $this->texpasport($this->owner)] + $body)
            ->assertJsonPath('data.approval_status', 'pending');
    }

    public function test_admins_only_and_a_missing_texpasport_is_404(): void
    {
        $tractor = Equipment::factory()->pending()->create(['user_id' => $this->owner->id, 'category_id' => $this->type]);
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/admin/equipment/{$tractor->id}/approve")->assertForbidden();
        $this->getJson("/api/admin/equipment/{$tractor->id}/texpasport")->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/admin/equipment/{$tractor->id}/texpasport")->assertNotFound();
    }

    public function test_an_admin_corrects_a_tractor_without_resetting_its_approval(): void
    {
        $tractor = $this->addTractor();
        $tractor->forceFill(['approval_status' => Equipment::APPROVED])->save();

        Sanctum::actingAs($this->admin);
        $this->putJson("/api/admin/equipment/{$tractor->id}", [
            'name' => 'MTZ-82', 'category_id' => $this->type, 'make' => 'Belarus', 'model' => '82.1', 'plate_number' => '10-AB-124',
            'horsepower' => 81, 'services' => [['category_id' => $this->sum, 'price_per_ha' => 70]],
            // The document is the owner's to send.
            'texpasport' => 'docs/1/other.pdf',
        ])->assertOk()
            ->assertJsonPath('data.plate_number', '10-AB-124')
            ->assertJsonPath('data.approval_status', 'approved')
            ->assertJsonPath('data.services.0.price_per_ha', 70);
        $this->assertNotSame('docs/1/other.pdf', $tractor->fresh()->texpasport_path);

        $log = AdminActionLog::where('action', 'equipment.updated')->sole();
        $this->assertEquals(['from' => '10-AB-123', 'to' => '10-AB-124'], $log->meta['changes']['plate_number']);
        $this->assertSame(81, $log->meta['changes']['horsepower']['to']);
        $this->assertArrayHasKey('services', $log->meta['changes']);
        $this->assertSame($this->owner->id, $log->meta['owner_id']);

        // The user page lists their machines.
        $this->getJson("/api/admin/users/{$this->owner->id}")->assertOk()
            ->assertJsonPath('equipment.0.id', $tractor->id)
            ->assertJsonPath('equipment.0.services.0.price_per_ha', 70);
    }

    public function test_an_admin_edits_an_account_and_its_tractor_side(): void
    {
        $other = $this->member(['phone' => '+994501112233']);
        $u = $this->member(['phone' => '+994502223344', 'name' => 'Köhnə Ad', 'region' => null]);

        Sanctum::actingAs($u);
        $this->patchJson("/api/admin/users/{$u->id}", ['name' => 'X'])->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/users/{$u->id}", ['phone' => '050 111 22 33'])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->patchJson("/api/admin/users/{$u->id}", ['is_farmer' => false, 'is_seller' => false, 'is_tractor_owner' => false, 'is_operator' => false])
            ->assertUnprocessable();

        $tractor = Category::where('slug', 'tractor')->value('id');
        $this->patchJson("/api/admin/users/{$u->id}", [
            'name' => 'Yeni Ad',
            'phone' => '050 999 88 77',
            'email' => 'yeni@example.com',
            'region' => 'shaki',
            'is_tractor_owner' => true,
            'is_operator' => true,
            'owner' => ['kind' => 'company', 'business_name' => 'Aqro MMC', 'voen' => '1234567890', 'drives_self' => true],
            'operator' => ['licence_number' => 'AZ-1', 'experience_years' => 5, 'radius_km' => 40, 'min_rate_per_ha' => 10, 'machine_type_ids' => [$tractor]],
        ])->assertOk()
            ->assertJsonPath('data.name', 'Yeni Ad')
            ->assertJsonPath('data.phone', '+994509998877')
            ->assertJsonPath('data.region', 'shaki');

        $u->refresh();
        $this->assertSame('pending', $u->owner_status->value);
        $this->assertSame('Aqro MMC', $u->ownerProfile->business_name);
        $this->assertSame(40, $u->operatorProfile->radius_km);
        $this->assertSame([$tractor], $u->operatorProfile->machineTypes->pluck('id')->all());
        // The home follows the rayon.
        $this->assertEqualsWithDelta(41.1919, (float) $u->home_lat, 0.0001);

        $changes = AdminActionLog::where('action', 'user.updated')->sole()->meta['changes'];
        $this->assertEquals(['from' => 'Köhnə Ad', 'to' => 'Yeni Ad'], $changes['name']);
        $this->assertEquals(['from' => '+994502223344', 'to' => '+994509998877'], $changes['phone']);
        $this->assertSame('Aqro MMC', $changes['owner.business_name']['to']);
        $this->assertSame([$tractor], $changes['operator.machine_type_ids']['to']);
        $this->assertNotNull($other->fresh());
    }

    public function test_nearby_follows_a_rayon_change(): void
    {
        // Based in Şəki (home and one tractor), another tractor in Gəncə.
        $this->owner->forceFill(['region' => 'shaki', 'home_lat' => 41.19, 'home_lng' => 47.17])->save();
        OperatorProfile::create(['user_id' => $this->owner->id, 'home_lat' => 41.19, 'home_lng' => 47.17]);
        $inShaki = Equipment::factory()->create(['user_id' => $this->owner->id, 'category_id' => $this->type, 'base_lat' => 41.20, 'base_lng' => 47.15, 'service_radius_km' => 30]);
        $inShaki->functions()->attach($this->sum, ['price_per_ha' => 64]);
        $inGanja = Equipment::factory()->create(['user_id' => $this->owner->id, 'category_id' => $this->type, 'base_lat' => 40.68, 'base_lng' => 46.36]);

        // A job near Lənkəran is out of reach.
        $lankaran = $this->member();
        Farm::factory()->create(['user_id' => $lankaran->id, 'latitude' => 38.76, 'longitude' => 48.85, 'size_hectares' => 5]);
        Sanctum::actingAs($lankaran);
        $this->postJson('/api/tractor-jobs', [
            'category_id' => $this->sum,
            'farm_id' => Farm::where('user_id', $lankaran->id)->value('id'),
            'window_start' => now('Asia/Baku')->addDays(30)->toDateString(),
            'window_end' => now('Asia/Baku')->addDays(40)->toDateString(),
        ])->assertCreated();
        Sanctum::actingAs($this->owner);
        $far = collect($this->getJson('/api/tractor-jobs/nearby')->json('data'))->firstWhere('customer.id', $lankaran->id);
        $this->assertSame('too_far', $far['cannot_take_reason']);

        $this->patchJson('/api/auth/profile', ['region' => 'lankaran'])->assertOk()->assertJsonPath('data.region', 'lankaran');

        $this->owner->refresh();
        $this->assertEqualsWithDelta(38.7536, (float) $this->owner->home_lat, 0.0001);
        $this->assertEqualsWithDelta(38.7536, (float) $inShaki->fresh()->base_lat, 0.0001);
        $this->assertEqualsWithDelta(38.7536, (float) $this->owner->operatorProfile->home_lat, 0.0001);
        // The Gəncə tractor stays.
        $this->assertEqualsWithDelta(40.68, (float) $inGanja->fresh()->base_lat, 0.0001);
        $near = collect($this->getJson('/api/tractor-jobs/nearby')->json('data'))->firstWhere('customer.id', $lankaran->id);
        $this->assertTrue($near['can_take']);
        $this->assertLessThan(5, $near['distance_km']);

        // A located point sent with the rayon wins for home.
        $this->patchJson('/api/auth/profile', ['region' => 'ganja', 'home_lat' => 40.70, 'home_lng' => 46.40])->assertOk();
        $this->assertEqualsWithDelta(40.70, (float) $this->owner->fresh()->home_lat, 0.0001);
    }
}
