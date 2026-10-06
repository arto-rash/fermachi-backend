<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AdminActionLog;
use App\Models\Banner;
use App\Models\Listing;
use App\Models\SupportThread;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The admin action log: what gets recorded, and the activity endpoint. */
class AdminAuditTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        Notification::fake();
        $this->admin = User::factory()->create(['name' => 'Admin Bəy']);
        $this->admin->assignRole(UserRole::Admin->value);
    }

    public function test_moderation_decisions_are_logged_with_their_reasons(): void
    {
        $a = Listing::factory()->pending()->create(['title' => 'MTZ 82']);
        $b = Listing::factory()->pending()->create(['title' => 'Kombayn']);
        Sanctum::actingAs($this->admin);

        $this->patchJson("/api/admin/listings/{$a->id}/approve", ['note' => 'Əla'])->assertOk();
        $this->patchJson("/api/admin/listings/{$b->id}/reject", ['reason' => 'Şəkil yoxdur'])->assertOk();

        $approved = AdminActionLog::where('action', 'listing.approved')->sole();
        $this->assertSame($this->admin->id, $approved->actor_id);
        $this->assertSame(['listing', $a->id], [$approved->subject_type, $approved->subject_id]);
        $this->assertEqualsCanonicalizing(['label' => 'MTZ 82', 'note' => 'Əla'], $approved->meta);

        $rejected = AdminActionLog::where('action', 'listing.rejected')->sole();
        $this->assertSame('Şəkil yoxdur', $rejected->meta['reason']);
    }

    public function test_user_suspension_and_reactivation_are_logged(): void
    {
        $member = User::factory()->create(['name' => 'Fermer Əli']);
        Sanctum::actingAs($this->admin);

        $this->patchJson("/api/admin/users/{$member->id}/suspend")->assertOk();
        $this->patchJson("/api/admin/users/{$member->id}/reactivate")->assertOk();

        $this->assertSame(
            ['user.reactivated', 'user.suspended'],
            AdminActionLog::forSubject('user', $member->id)->latest('id')->pluck('action')->map->value->all(),
        );
    }

    public function test_support_and_content_actions_are_logged(): void
    {
        $member = User::factory()->create();
        $thread = SupportThread::create(['user_id' => $member->id, 'status' => 'open']);
        Sanctum::actingAs($this->admin);

        $this->postJson("/api/admin/support/{$thread->id}/messages", ['body' => 'Salam'])->assertCreated();
        $this->patchJson("/api/admin/support/{$thread->id}/resolve")->assertOk();
        $banner = Banner::factory()->create();
        $this->patchJson("/api/admin/banners/{$banner->id}", ['is_active' => false])->assertOk();
        $this->deleteJson("/api/admin/banners/{$banner->id}")->assertNoContent();

        $this->assertEqualsCanonicalizing(
            ['support.replied', 'support.resolved', 'banner.updated', 'banner.deleted'],
            AdminActionLog::pluck('action')->map->value->all(),
        );
        $this->assertSame(['is_active'], AdminActionLog::where('action', 'banner.updated')->sole()->meta['fields']);
    }

    public function test_activity_endpoint_filters_and_keeps_labels_after_deletion(): void
    {
        $listing = Listing::factory()->pending()->create(['title' => 'Traktor T-40']);
        $member = User::factory()->create();
        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/listings/{$listing->id}/reject", ['reason' => 'Təkrar'])->assertOk();
        $this->patchJson("/api/admin/users/{$member->id}/suspend")->assertOk();
        $listing->delete();

        $this->getJson('/api/admin/activity')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.action', 'user.suspended')
            ->assertJsonPath('data.0.actor.name', 'Admin Bəy');

        $this->getJson('/api/admin/activity?action=listing.')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject.label', 'Traktor T-40')
            ->assertJsonPath('data.0.meta.reason', 'Təkrar');

        $this->getJson("/api/admin/activity?subject_type=user&subject_id={$member->id}")
            ->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/activity?q=T-40')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/admin/activity?action=listing.,user.')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/admin/activity?exclude=user.suspended')->assertOk()->assertJsonCount(1, 'data');
    }
}
