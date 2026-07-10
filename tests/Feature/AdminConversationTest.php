<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Conversation;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminConversationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function makeConversation(): Conversation
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $conversation = Conversation::create(['subject' => 'Deal', 'last_message_at' => now()]);
        $conversation->participants()->attach([$a->id, $b->id]);
        $conversation->messages()->create(['sender_id' => $a->id, 'body' => 'Salam, hazırdır?']);

        return $conversation;
    }

    public function test_admin_can_list_and_read_any_conversation(): void
    {
        $conversation = $this->makeConversation();

        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Admin->value);
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/conversations')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson("/api/admin/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.body', 'Salam, hazırdır?');
    }

    public function test_non_admin_cannot_view_others_conversations(): void
    {
        $conversation = $this->makeConversation();

        $member = User::factory()->create();
        $member->assignRole(UserRole::Member->value);
        Sanctum::actingAs($member);

        $this->getJson('/api/admin/conversations')->assertForbidden();
        $this->getJson("/api/admin/conversations/{$conversation->id}/messages")->assertForbidden();
    }
}
