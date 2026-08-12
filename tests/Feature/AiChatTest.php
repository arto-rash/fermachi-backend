<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Events\AiReplyDelta;
use App\Events\AiReplyDone;
use App\Jobs\GenerateAiReply;
use App\Models\AiConversation;
use App\Models\Farm;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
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

    /**
     * The reply is streamed (SSE) and the title is a plain JSON completion, so the
     * fake answers each shape: an SSE body when the request asks for `stream`,
     * otherwise a normal chat JSON for generateTitle().
     */
    protected function fakeAi(string $reply = 'Plant wheat in autumn.', string $title = 'Maize timing'): void
    {
        Http::fake(function ($request) use ($reply, $title) {
            if (($request['stream'] ?? false) === true) {
                $sse = 'data: '.json_encode(['choices' => [['delta' => ['content' => $reply]]]])."\n\n"
                    .'data: [DONE]'."\n\n";

                return Http::response($sse, 200);
            }

            return Http::response([
                'choices' => [['message' => ['role' => 'assistant', 'content' => $title]]],
            ], 200);
        });
    }

    public function test_a_user_can_start_a_chat_and_get_a_reply(): void
    {
        $this->fakeAi('Sow in spring.', 'Maize planting');
        Sanctum::actingAs($this->user);

        $convId = $this->postJson('/api/ai/conversations')->assertCreated()->json('data.id');

        // 202 immediately; the queued job (run inline under the sync queue) saves
        // the assistant reply and streams it over WebSocket.
        $this->postJson("/api/ai/conversations/$convId/messages", [
            'content' => 'When should I plant maize?',
        ])->assertStatus(202);

        $conv = AiConversation::find($convId);
        $this->assertNotEmpty($conv->title);
        $this->assertDatabaseHas('ai_messages', ['ai_conversation_id' => $convId, 'role' => 'user']);
        $this->assertDatabaseHas('ai_messages', [
            'ai_conversation_id' => $convId, 'role' => 'assistant', 'content' => 'Sow in spring.',
        ]);
    }

    public function test_sending_a_message_queues_the_reply_job_without_blocking(): void
    {
        Queue::fake();
        Sanctum::actingAs($this->user);
        $convId = $this->postJson('/api/ai/conversations')->json('data.id');

        $this->postJson("/api/ai/conversations/$convId/messages", ['content' => 'Hi'])
            ->assertStatus(202);

        Queue::assertPushed(
            GenerateAiReply::class,
            fn (GenerateAiReply $job) => $job->conversationId === (int) $convId && $job->queue === 'ai',
        );
        // User message persists synchronously; the assistant reply is deferred.
        $this->assertDatabaseHas('ai_messages', ['ai_conversation_id' => $convId, 'role' => 'user']);
        $this->assertDatabaseMissing('ai_messages', ['ai_conversation_id' => $convId, 'role' => 'assistant']);
    }

    public function test_the_reply_streams_over_the_user_channel(): void
    {
        Event::fake([AiReplyDelta::class, AiReplyDone::class]);
        $this->fakeAi('Rotate your crops.', 'Crop rotation');
        Sanctum::actingAs($this->user);
        $convId = $this->postJson('/api/ai/conversations')->json('data.id');

        $this->postJson("/api/ai/conversations/$convId/messages", ['content' => 'Advice?'])
            ->assertStatus(202);

        Event::assertDispatched(AiReplyDelta::class, fn (AiReplyDelta $e) => $e->userId === $this->user->id
            && $e->conversationId === (int) $convId);
        Event::assertDispatched(AiReplyDone::class, fn (AiReplyDone $e) => $e->userId === $this->user->id
            && $e->messageId !== null && $e->error === null);
    }

    public function test_an_image_attachment_is_stored_and_sent_to_the_model(): void
    {
        $this->fakeAi('That looks like leaf rust — remove affected leaves.', 'Leaf rust');
        Sanctum::actingAs($this->user);
        $convId = $this->postJson('/api/ai/conversations')->json('data.id');

        $url = 'https://pub-x.r2.dev/listings/leaf.jpg';
        $this->postJson("/api/ai/conversations/$convId/messages", [
            'content' => 'What disease is this?',
            'attachment_url' => $url,
        ])->assertStatus(202);

        $this->assertDatabaseHas('ai_messages', [
            'ai_conversation_id' => $convId,
            'role' => 'user',
            'attachment_url' => $url,
        ]);

        // The chat call to OpenRouter carries the image as a multimodal part.
        Http::assertSent(function ($request) use ($url) {
            if (($request['stream'] ?? false) !== true) {
                return false;
            }
            foreach ($request['messages'] as $m) {
                if (($m['role'] ?? '') !== 'user' || ! is_array($m['content'] ?? null)) {
                    continue;
                }
                foreach ($m['content'] as $part) {
                    if (($part['type'] ?? '') === 'image_url' && ($part['image_url']['url'] ?? '') === $url) {
                        return true;
                    }
                }
            }

            return false;
        });

        // And the stored message exposes it on the API.
        $this->getJson("/api/ai/conversations/$convId")
            ->assertOk()
            ->assertJsonFragment(['attachment_url' => $url]);
    }

    public function test_attachment_url_must_be_a_valid_url(): void
    {
        Sanctum::actingAs($this->user);
        $convId = $this->postJson('/api/ai/conversations')->json('data.id');

        $this->postJson("/api/ai/conversations/$convId/messages", [
            'content' => 'look',
            'attachment_url' => 'not-a-url',
        ])->assertStatus(422)->assertJsonValidationErrors(['attachment_url']);
    }

    public function test_the_assistant_is_given_the_users_farms_as_context(): void
    {
        $this->fakeAi();
        Farm::factory()->create(['user_id' => $this->user->id, 'name' => 'Günəş Bağı', 'primary_crop' => 'buğda']);
        Sanctum::actingAs($this->user);

        $convId = $this->postJson('/api/ai/conversations')->json('data.id');
        $this->postJson("/api/ai/conversations/$convId/messages", ['content' => 'Hi'])->assertStatus(202);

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

    public function test_free_ai_messages_are_capped_then_a_subscription_lifts_it(): void
    {
        $this->fakeAi();
        Queue::fake();
        Sanctum::actingAs($this->user);

        $conv = AiConversation::create(['user_id' => $this->user->id]);
        // Fill the free monthly quota (10) with prior user messages.
        for ($i = 0; $i < 10; $i++) {
            $conv->messages()->create(['role' => 'user', 'content' => "q{$i}"]);
        }

        // /me shows the quota exhausted and no active subscription.
        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.ai_free_remaining', 0)
            ->assertJsonPath('data.ai_premium_active', false);

        // The 11th message is blocked with 402 (Payment Required).
        $this->postJson("/api/ai/conversations/{$conv->id}/messages", ['content' => 'one more'])
            ->assertStatus(402);

        // Subscribing (stubbed) activates premium and lifts the cap.
        $this->postJson('/api/ai/subscribe')
            ->assertOk()
            ->assertJsonPath('data.ai_premium_active', true);

        $this->postJson("/api/ai/conversations/{$conv->id}/messages", ['content' => 'now allowed'])
            ->assertStatus(202);
    }

    /**
     * Imported listings have no provider, and `provider_id != $id` is null for
     * them in SQL rather than true. That comparison silently hid the entire
     * partner catalogue from the assistant, leaving it able to suggest only our
     * own handful of listings.
     */
    public function test_the_assistant_can_suggest_imported_listings(): void
    {
        $this->seed(\Database\Seeders\CatalogSeeder::class);
        $mine = \App\Models\Listing::factory()->goods()->create(['provider_id' => $this->user->id]);
        $partner = \App\Models\Listing::factory()->goods()->external()->create(['title' => 'Otbiçən Wokin']);

        $svc = app(\App\Services\Ai\AiService::class);
        $m = new \ReflectionMethod($svc, 'navigationContext');
        $m->setAccessible(true);
        $context = $m->invoke($svc, $this->user, 'otbiçən');

        $this->assertStringContainsString("fermachi:listing/{$partner->id}", $context);
        // Still never suggests the user their own listing.
        $this->assertStringNotContainsString("fermachi:listing/{$mine->id}", $context);
    }
}
