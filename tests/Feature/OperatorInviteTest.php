<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Conversation;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\OperatorProfile;
use App\Models\OwnerProfile;
use App\Models\User;
use App\Notifications\TractorJobNotification;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tractor jobs, phase 3 (FLOWS.md "Traktor işi" → Operator): the owner of a
 * won job invites a nearby approved operator at a pay per hectare; the
 * operator accepts or declines.
 */
class OperatorInviteTest extends TestCase
{
    use RefreshDatabase;

    protected User $farmer;

    protected User $owner;

    protected Equipment $tractor;

    protected int $tractorType;

    protected function setUp(): void
    {
        parent::setUp();
        $this->markTestSkipped('OFFERS (disabled): offers and driver invites are switched off; the owner who takes a job drives it. Remove this line to bring them back.');
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        config(['marketplace.tractor.enabled' => true]);
        Notification::fake();

        $this->tractorType = Category::where('slug', 'tractor')->value('id');
        $this->farmer = $this->member();
        // Ganja.
        Farm::factory()->create(['user_id' => $this->farmer->id, 'latitude' => 40.6828, 'longitude' => 46.3606, 'size_hectares' => 12.5]);
        $this->owner = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved']);
        $this->tractor = Equipment::factory()->create([
            'user_id' => $this->owner->id, 'category_id' => $this->tractorType,
            'base_lat' => 40.70, 'base_lng' => 46.40, 'service_radius_km' => 50,
        ]);
        $this->tractor->functions()->attach(Category::where('slug', 'primary-ploughing')->value('id'), ['price_per_ha' => 65]);
    }

    private function member(array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['phone_verified_at' => now()]);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    /** An approved, available tractor operator living at (lat, lng). */
    private function operator(float $lat = 40.69, float $lng = 46.37, array $profile = [], array $user = [], bool $drivesTractors = true): User
    {
        $u = $this->member($user + ['is_operator' => true, 'operator_status' => 'approved']);
        $p = OperatorProfile::create($profile + ['user_id' => $u->id, 'home_lat' => $lat, 'home_lng' => $lng, 'radius_km' => 50, 'is_available' => true]);
        if ($drivesTractors) {
            $p->machineTypes()->attach($this->tractorType);
        }

        return $u;
    }

    /** A job the farmer posted and accepted the owner's offer on (needs an operator). */
    private function wonJob(int $startInDays = 30, bool $selfOperated = false): Booking
    {
        Sanctum::actingAs($this->farmer);
        $start = now()->addDays($startInDays)->toDateString();
        $id = $this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => Farm::where('user_id', $this->farmer->id)->value('id'),
            'window_start' => $start,
            'window_end' => now()->addDays($startInDays + 10)->toDateString(),
            'price_min_per_ha' => 55,
            'price_max_per_ha' => 70,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->owner);
        $offer = $this->postJson("/api/tractor-jobs/{$id}/offers", [
            'equipment_id' => $this->tractor->id, 'price_per_ha' => 64,
            'start_date' => $start, 'end_date' => now()->addDays($startInDays + 1)->toDateString(),
            'self_operated' => $selfOperated,
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/job-offers/{$offer}/accept")->assertOk();

        return Booking::findOrFail($id);
    }

    private function invite(Booking $job, User $operator, float $rate = 8): int
    {
        Sanctum::actingAs($this->owner);

        return $this->postJson("/api/tractor-jobs/{$job->id}/invites", ['operator_id' => $operator->id, 'rate_per_ha' => $rate])
            ->assertCreated()->json('data.id');
    }

    public function test_only_nearby_approved_available_capable_free_operators_are_offered(): void
    {
        $job = $this->wonJob();
        $good = $this->operator();
        $this->operator(38.50, 48.80); // too far
        $this->operator(user: ['operator_status' => 'pending']); // not approved
        $this->operator(profile: ['is_available' => false]); // not taking work
        $this->operator(drivesTractors: false); // drives something else

        Sanctum::actingAs($this->owner);
        $res = $this->getJson("/api/tractor-jobs/{$job->id}/operators")->assertOk();
        $this->assertSame([$good->id], array_column($res->json('data'), 'id'));
        $res->assertJsonPath('suggested_rate_per_ha', 8)->assertJsonPath('live_invite', null);
        $this->assertArrayNotHasKey('phone', $res->json('data.0'));

        // Only the job's owner may look.
        Sanctum::actingAs($this->farmer);
        $this->getJson("/api/tractor-jobs/{$job->id}/operators")->assertForbidden();
    }

    public function test_an_accepted_invite_assigns_the_operator(): void
    {
        $job = $this->wonJob();
        $op = $this->operator();
        $invite = $this->invite($job, $op);
        Notification::assertSentTo($op, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_operator_invited');

        Sanctum::actingAs($op);
        $this->getJson('/api/operator-invites')->assertOk()
            ->assertJsonPath('data.0.id', $invite)
            ->assertJsonPath('data.0.total_pay', 100)
            ->assertJsonPath('data.0.job.hectares', 12.5);
        // Before accepting, the job itself is not theirs to see.
        $this->getJson("/api/bookings/{$job->id}")->assertForbidden();

        $this->patchJson("/api/operator-invites/{$invite}/accept")->assertOk()->assertJsonPath('data.status', 'accepted');
        $job->refresh();
        $this->assertSame($op->id, $job->operator_id);
        $this->assertEquals(8, (float) $job->operator_rate_per_ha);
        Notification::assertSentTo($this->owner, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_operator_accepted');
        Notification::assertSentTo($this->farmer, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_operator_assigned');

        // Now it's on their list and they see it.
        $this->getJson("/api/bookings/{$job->id}")->assertOk()
            ->assertJsonPath('data.my_role', 'operator')
            ->assertJsonPath('data.operator_pay', 100);
        $this->getJson('/api/bookings?role=operator')->assertOk()->assertJsonPath('data.0.id', $job->id);

        // The farmer sees who drives, not their phone until the job is funded.
        Sanctum::actingAs($this->farmer);
        $this->getJson("/api/bookings/{$job->id}")->assertOk()
            ->assertJsonPath('data.stage', 'awaiting_funding')
            ->assertJsonPath('data.operator.id', $op->id)
            ->assertJsonPath('data.operator.phone', null);
    }

    public function test_a_decline_leaves_the_job_open_for_another_operator(): void
    {
        $job = $this->wonJob();
        $a = $this->operator();
        $b = $this->operator(40.68, 46.35);
        $first = $this->invite($job, $a);

        // One live invite at a time.
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/tractor-jobs/{$job->id}/invites", ['operator_id' => $b->id, 'rate_per_ha' => 8])->assertUnprocessable();
        $this->getJson("/api/tractor-jobs/{$job->id}/operators")->assertJsonPath('live_invite.id', $first);

        Sanctum::actingAs($a);
        $this->patchJson("/api/operator-invites/{$first}/decline")->assertOk();
        Notification::assertSentTo($this->owner, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_operator_declined');
        $this->assertNull($job->fresh()->operator_id);
        $this->patchJson("/api/operator-invites/{$first}/accept")->assertUnprocessable();

        // Whoever declined isn't offered again.
        Sanctum::actingAs($this->owner);
        $ids = array_column($this->getJson("/api/tractor-jobs/{$job->id}/operators")->json('data'), 'id');
        $this->assertSame([$b->id], $ids);
        $this->invite($job, $b);
    }

    public function test_a_lapsed_invite_cannot_be_accepted_and_frees_the_job(): void
    {
        $job = $this->wonJob();
        $a = $this->operator();
        $invite = $this->invite($job, $a);
        $this->travel(49)->hours();

        Sanctum::actingAs($a);
        $this->getJson('/api/operator-invites')->assertJsonPath('data.0.status', 'expired');
        $this->patchJson("/api/operator-invites/{$invite}/accept")->assertUnprocessable();
        $this->invite($job, $this->operator(40.68, 46.35));
    }

    public function test_invites_are_checked(): void
    {
        $job = $this->wonJob();
        $op = $this->operator();
        $stranger = $this->operator(38.50, 48.80);

        Sanctum::actingAs($this->owner);
        // Paying the operator more than the job earns per hectare.
        $this->postJson("/api/tractor-jobs/{$job->id}/invites", ['operator_id' => $op->id, 'rate_per_ha' => 70])->assertUnprocessable();
        // Someone who isn't a fit.
        $this->postJson("/api/tractor-jobs/{$job->id}/invites", ['operator_id' => $stranger->id, 'rate_per_ha' => 8])->assertUnprocessable();
        // Not your job.
        Sanctum::actingAs($op);
        $this->postJson("/api/tractor-jobs/{$job->id}/invites", ['operator_id' => $op->id, 'rate_per_ha' => 8])->assertForbidden();

        // The owner can take an invite back.
        $invite = $this->invite($job, $op);
        $this->patchJson("/api/operator-invites/{$invite}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        Notification::assertSentTo($op, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_invite_cancelled');
    }

    public function test_an_operator_without_their_own_home_starts_from_the_accounts(): void
    {
        $job = $this->wonJob();
        // Signed up near the farm; the operator form doesn't ask for a place.
        $op = $this->member(['home_lat' => 40.69, 'home_lng' => 46.37]);
        Sanctum::actingAs($op);
        $this->putJson('/api/operator-profile', [
            'licence_photo_url' => 'https://example.com/l.jpg',
            'machine_type_ids' => [$this->tractorType],
        ])->assertOk()->assertJsonPath('data.home_lat', 40.69);
        $op->forceFill(['operator_status' => 'approved'])->save();

        Sanctum::actingAs($this->owner);
        $this->assertContains($op->id, array_column($this->getJson("/api/tractor-jobs/{$job->id}/operators")->json('data'), 'id'));
    }

    public function test_an_operator_cannot_take_two_jobs_on_the_same_days(): void
    {
        $op = $this->operator();
        $first = $this->wonJob();
        $second = $this->wonJob(startInDays: 60);
        // Move the second onto the first's days (the tractor check doesn't apply: one tractor, so free it).
        $second->update(['start_date' => $first->start_date, 'end_date' => $first->end_date, 'equipment_id' => null]);

        $a = $this->invite($first, $op);
        $b = $this->invite($second, $op);
        Sanctum::actingAs($op);
        $this->patchJson("/api/operator-invites/{$a}/accept")->assertOk();
        $this->patchJson("/api/operator-invites/{$b}/accept")->assertUnprocessable()->assertJsonPath('errors.code.0', 'operator_busy');

        // And once busy, they no longer show up for clashing jobs.
        Sanctum::actingAs($this->owner);
        $this->getJson("/api/tractor-jobs/{$second->id}/operators")->assertJsonCount(0, 'data');
    }

    public function test_an_owner_who_drives_assigns_themselves(): void
    {
        $this->owner->forceFill(['is_operator' => true, 'operator_status' => 'approved'])->save();
        $job = $this->wonJob();

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/tractor-jobs/{$job->id}/invites", ['operator_id' => $this->owner->id])->assertOk()->assertJsonPath('assigned', true);
        $job->refresh();
        $this->assertSame($this->owner->id, $job->operator_id);
        $this->assertEquals(0, (float) $job->operator_rate_per_ha);
        $this->assertSame('awaiting_funding', $job->tractorStage());
    }

    public function test_an_operator_can_step_off_before_the_work(): void
    {
        $job = $this->wonJob();
        $op = $this->operator();
        $invite = $this->invite($job, $op);
        Sanctum::actingAs($op);
        $this->patchJson("/api/operator-invites/{$invite}/accept")->assertOk();

        // Only the job's operator can.
        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/tractor-jobs/{$job->id}/operator/withdraw")->assertForbidden();

        Sanctum::actingAs($op);
        $this->patchJson("/api/tractor-jobs/{$job->id}/operator/withdraw")->assertOk();
        $this->assertSame('needs_operator', $job->fresh()->tractorStage());
        Notification::assertSentTo($this->owner, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_operator_withdrew');
        $this->getJson("/api/bookings/{$job->id}")->assertForbidden();
    }

    public function test_the_job_chat_follows_who_is_on_the_job(): void
    {
        // An earlier private chat between the same farmer and owner.
        $private = Conversation::create(['last_message_at' => now()]);
        $private->participants()->attach([$this->farmer->id, $this->owner->id]);

        $job = $this->wonJob();
        $thread = Conversation::findOrFail($job->conversation_id);
        $this->assertNotSame($private->id, $thread->id);
        $this->assertSame($job->id, $thread->booking_id);
        $this->assertSame($job->reference, $thread->subject);
        $this->assertEqualsCanonicalizing([$this->farmer->id, $this->owner->id], $thread->participants()->pluck('users.id')->all());

        $op = $this->operator();
        $invite = $this->invite($job, $op);
        Sanctum::actingAs($op);
        $this->getJson("/api/conversations/{$thread->id}")->assertForbidden();
        $this->patchJson("/api/operator-invites/{$invite}/accept")->assertOk();
        // All three talk in one place; the operator never sees the private chat.
        $this->getJson("/api/conversations/{$thread->id}")->assertOk()->assertJsonCount(3, 'data.participants');
        $this->postJson("/api/conversations/{$thread->id}/messages", ['body' => 'Sabah 8-də gəlirəm'])->assertCreated();
        $this->getJson("/api/conversations/{$private->id}")->assertForbidden();

        // Stepping off the job means leaving its chat.
        $this->patchJson("/api/tractor-jobs/{$job->id}/operator/withdraw")->assertOk();
        $this->getJson("/api/conversations/{$thread->id}")->assertForbidden();
        Sanctum::actingAs($this->farmer);
        $this->getJson("/api/conversations/{$thread->id}")->assertOk()->assertJsonCount(2, 'data.participants');
    }

    public function test_a_reopened_job_gives_the_next_owner_the_chat(): void
    {
        $job = $this->wonJob();
        $thread = $job->conversation_id;
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/bookings/{$job->id}/withdraw")->assertOk();
        Sanctum::actingAs($this->owner);
        $this->getJson("/api/conversations/{$thread}")->assertForbidden();

        $next = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved']);
        $tractor = Equipment::factory()->create([
            'user_id' => $next->id, 'category_id' => $this->tractorType,
            'base_lat' => 40.70, 'base_lng' => 46.40, 'service_radius_km' => 50,
        ]);
        $tractor->functions()->attach(Category::where('slug', 'primary-ploughing')->value('id'), ['price_per_ha' => 60]);
        Sanctum::actingAs($next);
        $start = $job->fresh()->window_start->toDateString();
        $offer = $this->postJson("/api/tractor-jobs/{$job->id}/offers", [
            'equipment_id' => $tractor->id, 'price_per_ha' => 60, 'start_date' => $start, 'end_date' => $start,
        ])->assertCreated()->json('data.id');
        Sanctum::actingAs($this->farmer);
        $this->patchJson("/api/job-offers/{$offer}/accept")->assertOk();

        Sanctum::actingAs($next);
        $this->getJson("/api/conversations/{$thread}")->assertOk();
    }

    public function test_an_owner_who_drives_offers_that_way_by_default(): void
    {
        $this->owner->forceFill(['is_operator' => true, 'operator_status' => 'approved'])->save();
        OwnerProfile::create(['user_id' => $this->owner->id, 'kind' => 'person', 'fin' => '5HK2L7P', 'drives_self' => true]);

        Sanctum::actingAs($this->farmer);
        $start = now()->addDays(30)->toDateString();
        $id = $this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => Farm::where('user_id', $this->farmer->id)->value('id'),
            'window_start' => $start, 'window_end' => now()->addDays(40)->toDateString(),
            'price_min_per_ha' => 55, 'price_max_per_ha' => 70,
        ])->json('data.id');

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/tractor-jobs/{$id}/offers", [
            'equipment_id' => $this->tractor->id, 'price_per_ha' => 64, 'start_date' => $start, 'end_date' => $start,
        ])->assertCreated()->assertJsonPath('data.self_operated', true);
    }

    public function test_driving_yourself_without_an_approved_licence_is_refused_not_ignored(): void
    {
        Sanctum::actingAs($this->farmer);
        $start = now()->addDays(30)->toDateString();
        $id = $this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => Farm::where('user_id', $this->farmer->id)->value('id'),
            'window_start' => $start, 'window_end' => now()->addDays(40)->toDateString(),
            'price_min_per_ha' => 55, 'price_max_per_ha' => 70,
        ])->json('data.id');

        Sanctum::actingAs($this->owner);
        $this->postJson("/api/tractor-jobs/{$id}/offers", [
            'equipment_id' => $this->tractor->id, 'price_per_ha' => 64, 'start_date' => $start, 'end_date' => $start, 'self_operated' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('self_operated');
    }

    public function test_a_job_still_on_the_old_pair_chat_moves_to_its_own(): void
    {
        $job = $this->wonJob();
        $pair = Conversation::create(['last_message_at' => now()]);
        $pair->participants()->attach([$this->farmer->id, $this->owner->id]);
        $job->forceFill(['conversation_id' => $pair->id])->save();

        $op = $this->operator();
        $invite = $this->invite($job, $op);
        Sanctum::actingAs($op);
        $this->patchJson("/api/operator-invites/{$invite}/accept")->assertOk();

        $thread = $job->fresh()->conversation_id;
        $this->assertNotSame($pair->id, $thread);
        $this->getJson("/api/conversations/{$thread}")->assertOk()->assertJsonCount(3, 'data.participants');
        // The old private chat stays theirs alone.
        $this->getJson("/api/conversations/{$pair->id}")->assertForbidden();
        $this->assertSame(2, $pair->participants()->count());
    }
}
