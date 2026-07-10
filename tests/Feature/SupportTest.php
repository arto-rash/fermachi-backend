<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\SupportThread;
use App\Models\User;
use App\Notifications\SupportMessageNotification;
use App\Notifications\SupportReplyNotification;
use App\Notifications\SupportResolvedNotification;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupportTest extends TestCase
{
    use RefreshDatabase;

    protected User $member;

    protected User $other;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        $this->member = User::factory()->create();
        $this->member->assignRole(UserRole::Member->value);

        $this->other = User::factory()->create();
        $this->other->assignRole(UserRole::Member->value);

        $this->admin = User::factory()->create();
        $this->admin->assignRole(UserRole::Admin->value);
    }

    public function test_member_message_creates_one_thread_and_notifies_admins(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->member);

        $this->postJson('/api/support/messages', ['body' => 'My listing vanished.'])
            ->assertCreated()
            ->assertJsonPath('data.body', 'My listing vanished.')
            ->assertJsonPath('data.sender_id', $this->member->id);

        $this->assertDatabaseCount('support_threads', 1);
        $thread = SupportThread::firstOrFail();
        $this->assertSame('open', $thread->status);
        $this->assertSame($this->member->id, $thread->user_id);

        Notification::assertSentTo($this->admin, SupportMessageNotification::class);
        Notification::assertNotSentTo($this->member, SupportMessageNotification::class);
    }

    public function test_member_thread_is_reused_not_duplicated(): void
    {
        Sanctum::actingAs($this->member);

        $this->postJson('/api/support/messages', ['body' => 'first'])->assertCreated();
        $this->postJson('/api/support/messages', ['body' => 'second'])->assertCreated();

        $this->assertDatabaseCount('support_threads', 1);
        $this->assertSame(2, SupportThread::firstOrFail()->messages()->count());
    }

    public function test_show_returns_the_callers_own_thread_with_messages(): void
    {
        Sanctum::actingAs($this->member);
        $this->postJson('/api/support/messages', ['body' => 'hello'])->assertCreated();

        $this->getJson('/api/support')
            ->assertOk()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.messages.0.body', 'hello');
    }

    public function test_admin_sees_pending_threads_with_unread_count(): void
    {
        Sanctum::actingAs($this->member);
        $this->postJson('/api/support/messages', ['body' => 'need help'])->assertCreated();

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/support')
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 1)
            ->assertJsonPath('data.0.user.id', $this->member->id);
    }

    public function test_admin_does_not_see_empty_threads(): void
    {
        // Opening support creates the thread; the member writes nothing.
        Sanctum::actingAs($this->member);
        $this->getJson('/api/support')->assertSuccessful();
        $this->assertDatabaseCount('support_threads', 1);

        // The empty thread must not surface to admins.
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/admin/support')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_admin_reply_is_stored_and_notifies_the_member(): void
    {
        Notification::fake();

        Sanctum::actingAs($this->member);
        $this->postJson('/api/support/messages', ['body' => 'help'])->assertCreated();
        $thread = SupportThread::firstOrFail();

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/admin/support/{$thread->id}/messages", ['body' => 'On it.'])
            ->assertCreated()
            ->assertJsonPath('data.body', 'On it.')
            ->assertJsonPath('data.sender_id', $this->admin->id);

        Notification::assertSentTo($this->member, SupportReplyNotification::class);
        $this->assertSame(2, $thread->fresh()->messages()->count());
    }

    public function test_admin_can_resolve_and_member_message_reopens(): void
    {
        Sanctum::actingAs($this->member);
        $this->postJson('/api/support/messages', ['body' => 'q'])->assertCreated();
        $thread = SupportThread::firstOrFail();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/support/{$thread->id}/resolve")
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');

        Sanctum::actingAs($this->member);
        $this->postJson('/api/support/messages', ['body' => 'still stuck'])->assertCreated();
        $this->assertSame('open', $thread->fresh()->status);
    }

    public function test_non_admin_cannot_use_admin_support_endpoints(): void
    {
        Sanctum::actingAs($this->member);
        $this->postJson('/api/support/messages', ['body' => 'hi'])->assertCreated();
        $thread = SupportThread::firstOrFail();

        $this->getJson('/api/admin/support')->assertForbidden();
        $this->getJson("/api/admin/support/{$thread->id}")->assertForbidden();
        $this->postJson("/api/admin/support/{$thread->id}/messages", ['body' => 'x'])->assertForbidden();
    }

    public function test_message_body_is_required_without_an_attachment(): void
    {
        Sanctum::actingAs($this->member);
        $this->postJson('/api/support/messages', ['body' => ''])->assertStatus(422);
    }

    public function test_member_can_send_an_image_only_support_message(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->member);

        $this->postJson('/api/support/messages', ['attachment_url' => 'https://cdn.example.com/help.jpg'])
            ->assertCreated()
            ->assertJsonPath('data.attachment_url', 'https://cdn.example.com/help.jpg')
            ->assertJsonPath('data.body', null);
    }

    public function test_resolve_notifies_member_and_member_can_rate(): void
    {
        Notification::fake();

        Sanctum::actingAs($this->member);
        $this->postJson('/api/support/messages', ['body' => 'help'])->assertCreated();
        $thread = SupportThread::firstOrFail();

        Sanctum::actingAs($this->admin);
        $this->patchJson("/api/admin/support/{$thread->id}/resolve")
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');

        Notification::assertSentTo($this->member, SupportResolvedNotification::class);
        $this->assertNotNull($thread->fresh()->resolved_at);

        Sanctum::actingAs($this->member);
        $this->postJson('/api/support/rate', ['rating' => 5, 'feedback' => 'Great help'])
            ->assertOk()
            ->assertJsonPath('data.rating', 5)
            ->assertJsonPath('data.feedback', 'Great help');
    }

    public function test_cannot_rate_an_unresolved_thread(): void
    {
        Sanctum::actingAs($this->member);
        $this->postJson('/api/support/messages', ['body' => 'help'])->assertCreated();

        $this->postJson('/api/support/rate', ['rating' => 5])->assertStatus(422);
    }
}
