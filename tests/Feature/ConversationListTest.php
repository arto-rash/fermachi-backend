<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Conversation;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The chat list shows each chat's newest message as its preview line. */
class ConversationListTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_chat_carries_its_last_message(): void
    {
        $this->seed(RoleSeeder::class);
        [$me, $them] = [User::factory()->create(), User::factory()->create()];
        $me->assignRole(UserRole::Member->value);
        $them->assignRole(UserRole::Member->value);
        $chat = Conversation::create(['last_message_at' => now()]);
        $chat->participants()->attach([$me->id, $them->id]);
        $chat->messages()->create(['sender_id' => $them->id, 'body' => 'Salam']);
        $this->travel(1)->minutes();
        $chat->messages()->create(['sender_id' => $me->id, 'body' => 'Sabah 8-də gəlirəm']);
        $empty = Conversation::create(['last_message_at' => now()->subDay()]);
        $empty->participants()->attach([$me->id, $them->id]);

        Sanctum::actingAs($me);
        $rows = collect($this->getJson('/api/conversations')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame('Sabah 8-də gəlirəm', $rows[$chat->id]['last_message']['body']);
        $this->assertSame($me->id, $rows[$chat->id]['last_message']['sender_id']);
        $this->assertFalse($rows[$chat->id]['last_message']['has_attachment']);
        $this->assertNull($rows[$empty->id]['last_message']);
    }
}
