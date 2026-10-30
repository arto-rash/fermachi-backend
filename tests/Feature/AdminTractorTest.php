<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AdminActionLog;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\OperatorProfile;
use App\Models\OwnerProfile;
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
 * Tractor jobs, phase 5 (FLOWS.md "Traktor işi" → Admin): approving owners
 * and operators, the tractor rules in the work inbox, the reference prices,
 * and a job's offers and invites on the admin booking page.
 */
class AdminTractorTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        config(['marketplace.tractor.enabled' => true]);
        Notification::fake();
        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
    }

    private function member(array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['phone_verified_at' => now()]);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    private function pendingOwner(): User
    {
        $u = $this->member(['is_tractor_owner' => true, 'owner_status' => 'pending']);
        OwnerProfile::create(['user_id' => $u->id, 'kind' => 'company', 'business_name' => 'Aqro Texnika MMC', 'voen' => '1234567890', 'drives_self' => false]);

        return $u;
    }

    private function pendingOperator(): User
    {
        $u = $this->member(['is_operator' => true, 'operator_status' => 'pending']);
        OperatorProfile::create(['user_id' => $u->id, 'licence_photo_url' => 'https://example.com/l.jpg', 'experience_years' => 4, 'home_lat' => 40.69, 'home_lng' => 46.37])
            ->machineTypes()->attach(Category::where('slug', 'tractor')->value('id'));

        return $u;
    }

    public function test_the_queue_lists_who_is_waiting_and_only_admins_see_it(): void
    {
        $owner = $this->pendingOwner();
        $operator = $this->pendingOperator();
        $this->member(['is_operator' => true, 'operator_status' => 'approved']);

        Sanctum::actingAs($owner);
        $this->getJson('/api/admin/tractor/approvals')->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/inbox/counts')->assertJsonPath('data.approvals_pending', 2);
        $rows = $this->getJson('/api/admin/tractor/approvals')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$owner->id, $operator->id], array_column(array_column($rows, 'user'), 'id'));
        $this->getJson('/api/admin/tractor/approvals?type=owner')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.owner.voen', '1234567890');
        $this->getJson('/api/admin/tractor/approvals?type=operator')
            ->assertJsonPath('data.0.operator.profile.licence_photo_url', 'https://example.com/l.jpg')
            ->assertJsonPath('data.0.operator.profile.machine_types.0.slug', 'tractor');
        $this->getJson('/api/admin/inbox')->assertJsonCount(2, 'data.approvals');
    }

    public function test_approving_an_owner_opens_the_tractor_side_and_is_logged(): void
    {
        $owner = $this->pendingOwner();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/users/{$owner->id}/tractor/owner/approve")->assertOk()
            ->assertJsonPath('data.owner.status', 'approved');

        $this->assertSame('user.owner_approved', AdminActionLog::sole()->action->value);
        Notification::assertSentTo($owner, TractorAccountNotification::class, fn ($n) => $n->type === 'owner_approved');
        $this->getJson('/api/admin/inbox/counts')->assertJsonPath('data.approvals_pending', 0);

        Sanctum::actingAs($owner->fresh());
        $this->getJson('/api/tractor-jobs/nearby')->assertOk();
    }

    public function test_a_rejection_needs_a_reason_and_tells_the_member(): void
    {
        $operator = $this->pendingOperator();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/users/{$operator->id}/tractor/operator/reject")->assertUnprocessable();
        $this->patchJson("/api/admin/users/{$operator->id}/tractor/operator/reject", ['reason' => 'Vəsiqə oxunmur'])->assertOk()
            ->assertJsonPath('data.operator.status', 'rejected')
            ->assertJsonPath('data.operator.rejection_reason', 'Vəsiqə oxunmur');

        $log = AdminActionLog::sole();
        $this->assertSame('user.operator_rejected', $log->action->value);
        $this->assertSame('Vəsiqə oxunmur', $log->meta['reason']);
        Notification::assertSentTo($operator, TractorAccountNotification::class, fn ($n) => $n->type === 'operator_rejected' && $n->reason === 'Vəsiqə oxunmur');

        // Someone who never applied can't be decided on.
        $plain = $this->member();
        $this->patchJson("/api/admin/users/{$plain->id}/tractor/owner/approve")->assertUnprocessable();
    }

    public function test_an_owner_who_drives_is_approved_in_one_go(): void
    {
        $u = $this->member([
            'is_tractor_owner' => true, 'owner_status' => 'pending',
            'is_operator' => true, 'operator_status' => 'pending',
        ]);
        OwnerProfile::create(['user_id' => $u->id, 'kind' => 'person', 'fin' => '5HK2L7P', 'drives_self' => true]);
        OperatorProfile::create(['user_id' => $u->id, 'licence_document_path' => 'docs/'.$u->id.'/l.jpg']);

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/users/{$u->id}/tractor/owner/approve")->assertOk()
            ->assertJsonPath('data.owner.status', 'approved')
            ->assertJsonPath('data.owner.kind', 'person')
            ->assertJsonPath('data.owner.drives_self', true)
            ->assertJsonPath('data.operator.status', 'approved');

        $this->assertTrue($u->fresh()->isApprovedOwner());
        $this->assertTrue($u->fresh()->isApprovedOperator());
        $this->assertEqualsCanonicalizing(['user.owner_approved', 'user.operator_approved'], AdminActionLog::pluck('action')->map->value->all());
        // One message, not two.
        Notification::assertSentToTimes($u, TractorAccountNotification::class, 1);
        // Already decided: a second click does nothing.
        $this->patchJson("/api/admin/users/{$u->id}/tractor/owner/approve")->assertUnprocessable();
    }

    public function test_the_review_shows_each_tractor_as_entered(): void
    {
        $u = $this->member(['is_tractor_owner' => true, 'owner_status' => 'pending']);
        OwnerProfile::create(['user_id' => $u->id, 'kind' => 'person', 'fin' => '5HK2L7P', 'drives_self' => false]);
        Equipment::factory()->create([
            'user_id' => $u->id, 'category_id' => Category::where('slug', 'tractor')->value('id'),
            'name' => 'Zomliyon 90 pro', 'make' => 'Zomlyon', 'model' => '90', 'year' => 2026, 'horsepower' => 90,
            'plate_number' => '10-AB-123', 'photos' => ['https://example.test/t.jpg'],
        ]);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/admin/users/{$u->id}/tractor")->assertOk()
            ->assertJsonPath('data.owner.tractors', 1)
            ->assertJsonPath('data.owner.tractor_list.0.make', 'Zomlyon')
            ->assertJsonPath('data.owner.tractor_list.0.model', '90')
            ->assertJsonPath('data.owner.tractor_list.0.plate_number', '10-AB-123')
            ->assertJsonPath('data.owner.tractor_list.0.photo_url', 'https://example.test/t.jpg');
    }

    public function test_documents_open_only_for_admins_through_an_expiring_link(): void
    {
        Storage::fake('local');
        $u = $this->member(['is_tractor_owner' => true, 'owner_status' => 'pending']);
        $path = UploadedFile::fake()->image('id.jpg')->store('docs/'.$u->id, 'local');
        OwnerProfile::create(['user_id' => $u->id, 'kind' => 'person', 'fin' => '5HK2L7P', 'id_document_path' => $path, 'drives_self' => false]);

        Sanctum::actingAs($u);
        $this->getJson("/api/admin/users/{$u->id}/documents/id")->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/tractor/approvals')->assertJsonPath('data.0.owner.has_id_document', true);
        $url = $this->getJson("/api/admin/users/{$u->id}/documents/id")->assertOk()->json('url');
        // A short-lived link to the private file (the fake disk marks it with
        // an expiry; the real local disk signs it).
        $this->assertStringContainsString($path, $url);
        $this->assertStringContainsString('expiration=', $url);
        $this->getJson("/api/admin/users/{$u->id}/documents/licence")->assertNotFound();
        $this->assertSame('user.document_viewed', AdminActionLog::sole()->action->value);
    }

    /** The ID card is the person's: it stays when an owner+driver becomes a driver only. */
    public function test_the_id_card_stays_visible_when_the_owner_side_is_turned_off(): void
    {
        Storage::fake('local');
        $u = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved', 'is_operator' => true, 'operator_status' => 'approved']);
        $path = UploadedFile::fake()->image('id.jpg')->store('docs/'.$u->id, 'local');
        OwnerProfile::create(['user_id' => $u->id, 'kind' => 'person', 'fin' => '5HK2L7P', 'id_document_path' => $path, 'drives_self' => true]);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/admin/users/{$u->id}/tractor")->assertOk()->assertJsonPath('data.has_id_document', true);
        $this->patchJson("/api/admin/users/{$u->id}", ['is_tractor_owner' => false])->assertOk();

        $this->getJson("/api/admin/users/{$u->id}/tractor")->assertOk()
            ->assertJsonPath('data.owner', null)
            ->assertJsonPath('data.has_id_document', true);
        $this->getJson("/api/admin/users/{$u->id}/documents/id")->assertOk();
    }

    public function test_reference_prices_and_fuel_price_are_edited_and_logged(): void
    {
        $sum = TractorService::whereHas('category', fn ($c) => $c->where('slug', 'primary-ploughing'))->firstOrFail();
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/tractor/services')->assertOk()->assertJsonPath('fuel_price_per_l', 1);

        $this->patchJson("/api/admin/tractor/services/{$sum->id}", ['reference_price_per_ha' => 72, 'fuel_l_per_ha' => 35])->assertOk()
            ->assertJsonPath('data.reference_price_per_ha', 72);
        $log = AdminActionLog::where('action', 'tractor_service.updated')->sole();
        $this->assertEquals(72, $log->meta['changes']['reference_price_per_ha']['to']);
        // Unchanged fields don't show up as changes.
        $this->assertArrayNotHasKey('fuel_l_per_ha', $log->meta['changes']);

        $this->patchJson("/api/admin/tractor/services/{$sum->id}", ['reference_price_per_ha' => -1])->assertUnprocessable();
        $this->putJson('/api/admin/tractor/settings', ['fuel_price_per_l' => 1.15])->assertOk()->assertJsonPath('fuel_price_per_l', 1.15);
        $this->assertSame(1, AdminActionLog::where('action', 'settings.tractor_updated')->count());
        // Everyone sees the new prices.
        $this->getJson('/api/tractor-services')->assertJsonPath('fuel_price_per_l', 1.15);
    }

    public function test_a_new_price_can_move_the_open_jobs_too(): void
    {
        $sum = TractorService::whereHas('category', fn ($c) => $c->where('slug', 'primary-ploughing'))->firstOrFail();
        $job = fn (string $status) => Booking::factory()->create([
            'category_id' => $sum->category_id, 'status' => $status, 'estimated_hectares' => 10, 'offered_price_per_ha' => 70,
        ]);
        [$waiting, $done] = [$job('pending'), $job('completed')];
        Sanctum::actingAs($this->admin);

        // Without the option only new jobs get the price.
        $this->patchJson("/api/admin/tractor/services/{$sum->id}", ['reference_price_per_ha' => 75])->assertOk()
            ->assertJsonPath('open_jobs_updated', 0);
        $this->assertEquals(70, $waiting->fresh()->offered_price_per_ha);

        $this->patchJson("/api/admin/tractor/services/{$sum->id}", ['reference_price_per_ha' => 80, 'apply_to_open_jobs' => true])->assertOk()
            ->assertJsonPath('data.reference_price_per_ha', 80)
            ->assertJsonPath('open_jobs_updated', 1);
        $this->assertEquals(80, $waiting->fresh()->offered_price_per_ha);
        $this->assertEquals(70, $done->fresh()->offered_price_per_ha);
        $this->assertSame(1, AdminActionLog::where('action', 'tractor_service.updated')->latest('id')->first()->meta['open_jobs_repriced']);
    }

    public function test_a_works_photo_and_season_are_edited_by_admins_only(): void
    {
        $sum = TractorService::whereHas('category', fn ($c) => $c->where('slug', 'primary-ploughing'))->firstOrFail();
        $body = ['image_url' => 'https://cdn.example.com/sum.jpg', 'season_months' => [11, 3, 3, 10]];

        Sanctum::actingAs($this->member());
        $this->patchJson("/api/admin/tractor/services/{$sum->id}", $body)->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/tractor/services/{$sum->id}", ['season_months' => [13]])->assertUnprocessable();
        $this->patchJson("/api/admin/tractor/services/{$sum->id}", ['image_url' => 'not a url'])->assertUnprocessable();
        $this->patchJson("/api/admin/tractor/services/{$sum->id}", ['season_months' => [3, 10, 11], 'image_url' => $body['image_url']])->assertOk()
            ->assertJsonPath('data.image_url', $body['image_url'])
            ->assertJsonPath('data.season_months', [3, 10, 11]);
        $log = AdminActionLog::where('action', 'tractor_service.updated')->sole();
        $this->assertSame([3, 10, 11], $log->meta['changes']['season_months']['to']);

        // Sent back unchanged: nothing new to log. Null goes back to the apps' photo.
        $this->patchJson("/api/admin/tractor/services/{$sum->id}", ['season_months' => [11, 10, 3]])->assertOk();
        $this->assertSame(1, AdminActionLog::where('action', 'tractor_service.updated')->count());
        $this->patchJson("/api/admin/tractor/services/{$sum->id}", ['image_url' => null])->assertOk()->assertJsonPath('data.image_url', null);
    }

    public function test_tractor_jobs_nobody_took_reach_the_inbox(): void
    {
        $farmer = $this->member();
        $farm = Farm::factory()->create(['user_id' => $farmer->id, 'latitude' => 40.6828, 'longitude' => 46.3606, 'size_hectares' => 12.5]);
        $owner = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved']);
        $tractor = Equipment::factory()->create([
            'user_id' => $owner->id, 'category_id' => Category::where('slug', 'tractor')->value('id'),
            'base_lat' => 40.70, 'base_lng' => 46.40,
        ]);
        $tractor->functions()->attach(Category::where('slug', 'primary-ploughing')->value('id'), ['price_per_ha' => 64]);
        $post = function (int $days) use ($farmer, $farm) {
            Sanctum::actingAs($farmer);

            return $this->postJson('/api/tractor-jobs', [
                'category_id' => Category::where('slug', 'primary-ploughing')->value('id'), 'farm_id' => $farm->id,
                'window_start' => now('Asia/Baku')->addDays($days)->toDateString(), 'window_end' => now('Asia/Baku')->addDays($days + 5)->toDateString(),
            ])->json('data.id');
        };

        $nobody = $post(2);
        $later = $post(40); // far off: not yet a worry
        $taken = $post(2);
        Sanctum::actingAs($owner);
        $this->postJson("/api/tractor-jobs/{$taken}/take")->assertOk();

        Sanctum::actingAs($this->admin);
        $rows = collect($this->getJson('/api/admin/bookings?attention=1&kind=tractor_job')->json('data'))->pluck('attention_reason', 'id');
        $this->assertSame('tractor_no_offers', $rows[$nobody]);
        // Taken, with its payment not yet due: nothing to do.
        $this->assertArrayNotHasKey($taken, $rows->all());
        $this->assertArrayNotHasKey($later, $rows->all());

        $this->getJson("/api/admin/bookings/{$taken}")->assertOk()->assertJsonPath('data.tractor.id', $tractor->id);
    }
}
