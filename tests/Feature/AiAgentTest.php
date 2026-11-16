<?php

namespace Tests\Feature;

use App\Enums\BookingStatus;
use App\Enums\UserRole;
use App\Models\AiAction;
use App\Models\AiConversation;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Farm;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Köməkçi: the model calls tools, orders and cancellations become cards, and
 * only the user's tap on a card changes anything.
 */
class AiAgentTest extends TestCase
{
    use RefreshDatabase;

    protected User $farmer;

    protected Farm $farm;

    /** @var list<array<string, mixed>> requests the fake model received */
    protected array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        config(['marketplace.tractor.enabled' => true, 'ai.agent_enabled' => true]);
        Notification::fake();

        $this->farmer = $this->member();
        $this->farm = Farm::factory()->create(['user_id' => $this->farmer->id, 'name' => 'Buğda sahəsi', 'latitude' => 40.68, 'longitude' => 46.36, 'size_hectares' => 5]);
    }

    private function member(): User
    {
        $u = User::factory()->create(['phone_verified_at' => now(), 'ai_premium_until' => now()->addDays(7), 'ai_trial_started_at' => now()]);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    /**
     * Each streamed request takes the next round: ['tool' => [name, args]]
     * (sent as two argument fragments, as providers do) or ['text' => ...].
     */
    private function fakeModel(array $rounds): void
    {
        Http::fake(function ($request) use (&$rounds) {
            if (($request['stream'] ?? false) !== true) {
                return Http::response(['choices' => [['message' => ['content' => 'Traktor sifarişi']]]], 200);
            }
            $this->sent[] = $request->data();
            $round = array_shift($rounds) ?? ['text' => 'OK'];
            $line = fn ($delta, $finish = null) => 'data: '.json_encode(['choices' => [['delta' => $delta, 'finish_reason' => $finish]]])."\n\n";

            if (isset($round['tool'])) {
                [$name, $args] = $round['tool'];
                $json = json_encode($args);
                $half = intdiv(strlen($json), 2);
                $sse = $line(['tool_calls' => [['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => $name, 'arguments' => substr($json, 0, $half)]]]])
                    .$line(['tool_calls' => [['index' => 0, 'function' => ['arguments' => substr($json, $half)]]]])
                    .$line([], 'tool_calls').'data: [DONE]'."\n\n";
            } else {
                $sse = $line(['content' => $round['text']]).$line([], 'stop').'data: [DONE]'."\n\n";
            }

            return Http::response($sse, 200);
        });
    }

    private function ask(User $user, string $text): AiConversation
    {
        Sanctum::actingAs($user);
        $id = $this->postJson('/api/ai/conversations')->assertCreated()->json('data.id');
        $this->postJson("/api/ai/conversations/$id/messages", ['content' => $text])->assertStatus(202);

        return AiConversation::find($id);
    }

    private function draftOrder(): array
    {
        $this->fakeModel([
            ['tool' => ['draft_order', ['service_slug' => 'primary-ploughing', 'farm_id' => $this->farm->id, 'window_start' => now('Asia/Baku')->addDay()->toDateString(), 'window_end' => now('Asia/Baku')->addDay()->toDateString()]]],
            ['text' => 'Hazırladım, yoxlayıb təsdiqləyin.'],
        ]);
        $conv = $this->ask($this->farmer, 'Sabah sahəmə şum lazımdır');
        $card = $conv->messages()->where('role', 'assistant')->first()->cards()[0];

        return [$conv, $card];
    }

    public function test_an_order_request_shows_a_card_and_places_nothing(): void
    {
        [$conv, $card] = $this->draftOrder();

        $this->assertSame(0, Booking::count());
        $this->assertSame('order', $card['type']);
        $this->assertSame('primary-ploughing', $card['service']['slug']);
        $this->assertEquals(5, $card['hectares']);
        $this->assertSame($this->farm->id, $card['farm']['id']);
        $this->assertNotNull($card['total']);
        $this->assertDatabaseHas('ai_actions', ['id' => $card['action_id'], 'status' => 'pending', 'type' => 'order']);

        // The model got the tools, then the tool result to answer from.
        $this->assertNotEmpty($this->sent[0]['tools']);
        $this->assertSame('tool', end($this->sent[1]['messages'])['role']);

        // The thread shows the card with its state.
        $this->getJson("/api/ai/conversations/{$conv->id}")
            ->assertJsonPath('data.messages.1.cards.0.type', 'order')
            ->assertJsonPath('data.messages.1.cards.0.status', 'pending')
            ->assertJsonPath('data.messages.1.content', 'Hazırladım, yoxlayıb təsdiqləyin.');
    }

    public function test_confirming_places_the_order_once(): void
    {
        [, $card] = $this->draftOrder();

        $first = $this->postJson("/api/ai/actions/{$card['action_id']}/confirm")->assertOk()
            ->assertJsonPath('data.status', 'done')->json('data.result.booking_id');
        $again = $this->postJson("/api/ai/actions/{$card['action_id']}/confirm")->assertOk()->json('data.result.booking_id');

        $this->assertSame($first, $again);
        $this->assertSame(1, Booking::count());
        $job = Booking::find($first);
        $this->assertSame($this->farmer->id, $job->customer_id);
        $this->assertSame(BookingStatus::Pending, $job->status);
        $this->assertSame(Category::where('slug', 'primary-ploughing')->value('id'), $job->category_id);
    }

    public function test_someone_elses_card_cannot_be_confirmed(): void
    {
        [, $card] = $this->draftOrder();

        Sanctum::actingAs($this->member());
        $this->postJson("/api/ai/actions/{$card['action_id']}/confirm")->assertNotFound();
        $this->assertSame(0, Booking::count());
    }

    public function test_an_expired_card_does_nothing(): void
    {
        [, $card] = $this->draftOrder();
        AiAction::whereKey($card['action_id'])->update(['expires_at' => now()->subMinute()]);

        $this->postJson("/api/ai/actions/{$card['action_id']}/confirm")->assertStatus(410)->assertJsonPath('data.status', 'expired');
        $this->assertSame(0, Booking::count());
    }

    public function test_a_card_that_no_longer_holds_fails_with_the_reason(): void
    {
        [, $card] = $this->draftOrder();
        $this->farm->delete();

        $this->postJson("/api/ai/actions/{$card['action_id']}/confirm")->assertStatus(422);
        $this->assertDatabaseHas('ai_actions', ['id' => $card['action_id'], 'status' => 'failed']);
        $this->assertSame(0, Booking::count());
    }

    public function test_without_a_farm_the_card_asks_for_the_place(): void
    {
        $this->farm->delete();
        $this->fakeModel([
            ['tool' => ['draft_order', ['service_slug' => 'primary-ploughing', 'hectares' => 3, 'window_start' => now('Asia/Baku')->toDateString(), 'window_end' => now('Asia/Baku')->toDateString()]]],
            ['text' => 'Sahəni xəritədə seçin.'],
        ]);
        $card = $this->ask($this->farmer, 'Bu gün 3 hektar şum')->messages()->where('role', 'assistant')->first()->cards()[0];

        $this->assertTrue($card['needs_place']);
        $this->assertArrayNotHasKey('action_id', $card);
        $this->assertSame(0, AiAction::count());
    }

    public function test_cancelling_goes_through_a_card(): void
    {
        Sanctum::actingAs($this->farmer);
        $jobId = $this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => $this->farm->id,
            'window_start' => now('Asia/Baku')->addDays(10)->toDateString(),
            'window_end' => now('Asia/Baku')->addDays(12)->toDateString(),
        ])->assertCreated()->json('data.id');

        $this->fakeModel([
            ['tool' => ['draft_cancel', ['job_id' => $jobId]]],
            ['text' => 'Ləğv kartı hazırdır.'],
        ]);
        $card = $this->ask($this->farmer, 'Sifarişimi ləğv et')->messages()->where('role', 'assistant')->first()->cards()[0];

        $this->assertSame('cancel', $card['type']);
        $this->assertNull($card['fee']);
        $this->assertSame(BookingStatus::Pending, Booking::find($jobId)->status);

        $this->postJson("/api/ai/actions/{$card['action_id']}/confirm")->assertOk();
        $this->assertSame(BookingStatus::Cancelled, Booking::find($jobId)->status);
    }

    public function test_the_agent_cannot_see_or_cancel_other_peoples_jobs(): void
    {
        $other = $this->member();
        $otherFarm = Farm::factory()->create(['user_id' => $other->id, 'size_hectares' => 4]);
        Sanctum::actingAs($other);
        $jobId = $this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => $otherFarm->id,
            'window_start' => now('Asia/Baku')->addDays(10)->toDateString(),
            'window_end' => now('Asia/Baku')->addDays(10)->toDateString(),
        ])->assertCreated()->json('data.id');

        $this->fakeModel([
            ['tool' => ['draft_cancel', ['job_id' => $jobId]]],
            ['text' => 'Tapılmadı.'],
        ]);
        $reply = $this->ask($this->farmer, 'Ləğv et')->messages()->where('role', 'assistant')->first();

        $this->assertSame([], $reply->cards());
        $this->assertStringContainsString('not_found', end($this->sent[1]['messages'])['content']);
        $this->assertSame(0, AiAction::count());
    }

    public function test_a_job_question_gets_a_status_card_without_phone_numbers(): void
    {
        Sanctum::actingAs($this->farmer);
        $jobId = $this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => $this->farm->id,
            'window_start' => now('Asia/Baku')->addDays(3)->toDateString(),
            'window_end' => now('Asia/Baku')->addDays(4)->toDateString(),
        ])->assertCreated()->json('data.id');

        $this->fakeModel([
            ['tool' => ['get_job', ['job_id' => $jobId]]],
            ['text' => 'Hələ traktor sahibi tapılmayıb.'],
        ]);
        $reply = $this->ask($this->farmer, 'Sifarişim haradadır?')->messages()->where('role', 'assistant')->first();

        $this->assertSame('job', $reply->cards()[0]['type']);
        $this->assertSame('open', $reply->cards()[0]['stage']);
        $this->assertStringNotContainsString('phone', end($this->sent[1]['messages'])['content']);
    }

    public function test_choices_become_buttons(): void
    {
        $this->fakeModel([
            ['tool' => ['offer_choices', ['options' => ['Çizel', 'Şum', 'Şum', '  ']]]],
            ['text' => 'Hansı iş lazımdır?'],
        ]);
        $reply = $this->ask($this->farmer, 'Traktor lazımdır')->messages()->where('role', 'assistant')->first();

        $this->assertSame(['type' => 'choices', 'options' => ['Çizel', 'Şum']], $reply->cards()[0]);
        $this->getJson("/api/ai/conversations/{$reply->ai_conversation_id}")->assertJsonPath('data.messages.1.cards.0.options.1', 'Şum');
    }
}
