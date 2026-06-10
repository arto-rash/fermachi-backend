<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Farm;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiChatTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->user = User::factory()->create();
        $this->user->assignRole(UserRole::Member->value);
    }

    protected function fakeAi(string $reply = 'Plant wheat in autumn.'): void
    {
        Http::fake([
            '*/chat/completions' => Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => $reply]]],
            ], 200),
        ]);
    }

    public function test_a_user_can_start_a_chat_and_get_a_reply(): void
    {
        $this->fakeAi('Sow in spring.');
        Sanctum::actingAs($this->user);

        $convId = $this->postJson('/api/ai/conversations')->assertCreated()->json('data.id');

        $res = $this->postJson("/api/ai/conversations/$convId/messages", [
            'content' => 'When should I plant maize?',
        ])->assertOk();

        $res->assertJsonPath('message.role', 'assistant')
            ->assertJsonPath('message.content', 'Sow in spring.');

        // The chat gets an auto-generated (non-empty) title rather than a copy of the message.
        $conv = \App\Models\AiConversation::find($convId);
        $this->assertNotNull($conv->title);
        $this->assertNotEmpty($conv->title);
        $this->assertDatabaseHas('ai_messages', ['ai_conversation_id' => $convId, 'role' => 'user']);
        $this->assertDatabaseHas('ai_messages', ['ai_conversation_id' => $convId, 'role' => 'assistant']);
    }

    public function test_the_assistant_is_given_the_users_farms_as_context(): void
    {
        $this->fakeAi();
        Farm::factory()->create(['user_id' => $this->user->id, 'name' => 'Günəş Bağı', 'primary_crop' => 'buğda']);
        Sanctum::actingAs($this->user);

        $convId = $this->postJson('/api/ai/conversations')->json('data.id');
        $this->postJson("/api/ai/conversations/$convId/messages", ['content' => 'Hi'])->assertOk();

        Http::assertSent(function ($request) {
            $system = $request['messages'][0]['content'] ?? '';

            return $request['messages'][0]['role'] === 'system'
                && str_contains($system, 'Günəş Bağı')
                && str_contains($system, 'buğda');
        });
    }

    public function test_a_user_can_keep_several_chats_and_list_them(): void
    {
        $this->fakeAi();
        Sanctum::actingAs($this->user);

        $this->postJson('/api/ai/conversations');
        $this->postJson('/api/ai/conversations');

        $this->getJson('/api/ai/conversations')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_a_user_cannot_access_another_users_chat(): void
    {
        $other = User::factory()->create();
        $conv = $other->aiConversations()->create(['title' => 'Secret']);

        Sanctum::actingAs($this->user);
        $this->getJson("/api/ai/conversations/{$conv->id}")->assertForbidden();
        $this->postJson("/api/ai/conversations/{$conv->id}/messages", ['content' => 'hi'])->assertForbidden();
        $this->deleteJson("/api/ai/conversations/{$conv->id}")->assertForbidden();
    }

    public function test_a_user_can_delete_a_chat(): void
    {
        Sanctum::actingAs($this->user);
        $convId = $this->postJson('/api/ai/conversations')->json('data.id');

        $this->deleteJson("/api/ai/conversations/$convId")->assertNoContent();
        $this->assertDatabaseMissing('ai_conversations', ['id' => $convId]);
    }

    public function test_usage_returns_a_percentage_of_the_credit_limit(): void
    {
        Http::fake([
            '*/auth/key' => Http::response([
                'data' => ['usage' => 0.3, 'limit' => 10, 'limit_remaining' => 9.7],
            ], 200),
        ]);
        Sanctum::actingAs($this->user);

        $this->getJson('/api/ai/usage')
            ->assertOk()
            ->assertJsonPath('percent', 3)   // 0.3 / 10 = 3%
            ->assertJsonPath('limit', 10);
    }
}
