<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Farm;
use App\Models\OwnerProfile;
use App\Models\User;
use App\Notifications\TractorAccountNotification;
use App\Notifications\TractorJobNotification;
use App\Services\Sms\ArraySmsDriver;
use App\Services\Sms\SmsDriver;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Company drivers (FLOWS.md "Traktor işi" → Şirkət operatorları): a company
 * assigns operators to its tractors; they take jobs with them and the money
 * goes to the company.
 */
class CrewTest extends TestCase
{
    use RefreshDatabase;

    private ArraySmsDriver $sms;

    private User $company;

    private Equipment $tractor;

    private Farm $farm;

    private User $farmer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        config(['marketplace.tractor.enabled' => true]);
        Notification::fake();
        $this->sms = new ArraySmsDriver;
        $this->app->instance(SmsDriver::class, $this->sms);

        $this->company = $this->owner(OwnerProfile::COMPANY, ['region' => 'ganja', 'home_lat' => 40.68, 'home_lng' => 46.36]);
        $this->tractor = $this->tractorOf($this->company);
        $this->farmer = $this->member();
        $this->farm = Farm::factory()->create(['user_id' => $this->farmer->id, 'latitude' => 40.6828, 'longitude' => 46.3606, 'size_hectares' => 12]);
    }

    private function member(array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['phone_verified_at' => now()]);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    private function owner(string $kind, array $attrs = [], string $status = 'approved'): User
    {
        $u = $this->member($attrs);
        $u->forceFill(['is_tractor_owner' => true, 'owner_status' => $status])->save();
        OwnerProfile::create(['user_id' => $u->id, 'kind' => $kind, 'business_name' => $kind === OwnerProfile::COMPANY ? 'Aqro Texnika MMC' : null]);

        return $u;
    }

    private function operator(): User
    {
        $u = $this->member(['phone' => '+994501112233']);
        $u->forceFill(['is_operator' => true, 'operator_status' => 'approved'])->save();

        return $u;
    }

    private function tractorOf(User $owner): Equipment
    {
        $t = Equipment::factory()->create([
            'user_id' => $owner->id, 'category_id' => Category::where('slug', 'tractor')->value('id'),
            'base_lat' => 40.70, 'base_lng' => 46.35, 'service_radius_km' => 50,
        ]);
        $t->functions()->attach(Category::where('slug', 'primary-ploughing')->value('id'), ['price_per_ha' => 65]);

        return $t;
    }

    private function postJob(int $days = 4): int
    {
        Sanctum::actingAs($this->farmer);

        return $this->postJson('/api/tractor-jobs', [
            'category_id' => Category::where('slug', 'primary-ploughing')->value('id'),
            'farm_id' => $this->farm->id,
            'window_start' => now()->addMonth()->toDateString(),
            'window_end' => now()->addMonth()->addDays($days - 1)->toDateString(),
        ])->assertCreated()->json('data.id');
    }

    private function addCrew(User $who, array $body = ['all' => true]): void
    {
        Sanctum::actingAs($this->company);
        $this->postJson('/api/crew', ['phone' => $who->phone] + $body)->assertCreated();
    }

    public function test_only_an_approved_company_manages_operators(): void
    {
        foreach ([$this->owner(OwnerProfile::PERSON), $this->owner(OwnerProfile::COMPANY, [], 'pending'), $this->member()] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/crew')->assertForbidden();
            $this->getJson('/api/crew/lookup?phone=501112233')->assertForbidden();
            $this->postJson('/api/crew', ['phone' => '501112233', 'all' => true])->assertForbidden();
        }

        Sanctum::actingAs($this->company);
        $this->getJson('/api/crew')->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('tractors.0.id', $this->tractor->id);
    }

    public function test_an_existing_account_is_assigned_at_once_and_notified(): void
    {
        $farmer = $this->member(['phone' => '+994507654321', 'name' => 'Vüqar']);
        Sanctum::actingAs($this->company);
        $this->getJson('/api/crew/lookup?phone=050 765 43 21')->assertOk()->assertExactJson(['exists' => true, 'name' => 'Vüqar']);

        $this->postJson('/api/crew', ['phone' => '0507654321', 'equipment_ids' => [$this->tractor->id]])->assertCreated()
            ->assertJsonPath('data.id', $farmer->id)
            ->assertJsonPath('data.equipment_ids', [$this->tractor->id]);

        $farmer->refresh();
        $this->assertTrue($farmer->isApprovedOperator());
        $this->assertNotNull($farmer->operatorProfile);
        $this->assertTrue($farmer->operatorProfile->machineTypes()->where('slug', 'tractor')->exists());
        Notification::assertSentTo($farmer, TractorAccountNotification::class, fn ($n) => $n->type === 'crew_added' && $n->params['company'] === 'Aqro Texnika MMC');
        $this->assertSame(0, $this->sms->count());

        // Not myself, not an admin.
        $this->postJson('/api/crew', ['phone' => $this->company->phone, 'all' => true])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $admin = $this->member(['phone' => '+994509990000']);
        $admin->assignRole(UserRole::Admin->value);
        $this->postJson('/api/crew', ['phone' => $admin->phone, 'all' => true])->assertUnprocessable()->assertJsonValidationErrors('phone');
    }

    public function test_a_new_number_gets_an_approved_account_and_an_sms(): void
    {
        Sanctum::actingAs($this->company);
        $this->getJson('/api/crew/lookup?phone=+994551234567')->assertOk()->assertExactJson(['exists' => false, 'name' => null]);
        $this->postJson('/api/crew', ['phone' => '+994551234567', 'all' => true])->assertUnprocessable()->assertJsonValidationErrors('name');
        // A new account needs a full name, like registration.
        $this->postJson('/api/crew', ['phone' => '+994551234567', 'name' => 'Əli', 'all' => true])->assertUnprocessable()->assertJsonValidationErrors('name');

        $id = $this->postJson('/api/crew', ['phone' => '+994551234567', 'name' => 'Əli Məmmədov', 'all' => true])->assertCreated()->json('data.id');

        $user = User::findOrFail($id);
        $this->assertSame('+994551234567', $user->phone);
        $this->assertTrue($user->isApprovedOperator());
        $this->assertTrue($user->hasRole(UserRole::Member->value));
        $this->assertSame('ganja', $user->region);
        $this->assertSame(40.68, (float) $user->home_lat);
        $this->assertNull($user->phone_verified_at);
        $this->assertNotNull($user->operatorProfile);
        $this->assertSame(1, $this->sms->count());
        $this->assertSame('+994551234567', $this->sms->last()['to']);
        $this->assertStringContainsString('Aqro Texnika MMC sizi Fermachi-de operator', $this->sms->last()['text']);
        Notification::assertNothingSentTo($user);
    }

    public function test_assign_all_takes_every_current_tractor_and_only_mine(): void
    {
        $second = $this->tractorOf($this->company);
        // Not a tractor: never assignable.
        Equipment::factory()->create(['user_id' => $this->company->id]);
        $other = $this->tractorOf($this->owner(OwnerProfile::COMPANY));
        $op = $this->operator();

        Sanctum::actingAs($this->company);
        $this->postJson('/api/crew', ['phone' => $op->phone, 'equipment_ids' => [$other->id]])->assertUnprocessable()->assertJsonValidationErrors('equipment_ids');
        $this->postJson('/api/crew', ['phone' => $op->phone, 'equipment_ids' => []])->assertUnprocessable()->assertJsonValidationErrors('equipment_ids');
        $this->postJson('/api/crew', ['phone' => $op->phone, 'all' => true])->assertCreated()
            ->assertJsonPath('data.equipment_ids', [$this->tractor->id, $second->id]);
        // A tractor added later isn't assigned by the earlier "all".
        $this->tractorOf($this->company);
        $this->getJson('/api/crew')->assertJsonPath('data.0.equipment_ids', [$this->tractor->id, $second->id])->assertJsonCount(3, 'tractors');
    }

    public function test_the_operator_sees_assigned_tractors_and_takes_jobs_for_the_company(): void
    {
        $op = $this->operator();
        $this->addCrew($op);
        $this->getJson('/api/equipment')->assertOk()
            ->assertJsonPath('data.0.is_mine', true)
            ->assertJsonPath('data.0.operators.0.id', $op->id);

        $own = $this->tractorOf($op);
        Sanctum::actingAs($op);
        $list = $this->getJson('/api/equipment')->assertOk()->json('data');
        $this->assertSame([$own->id, $this->tractor->id], array_column($list, 'id'));
        $this->assertTrue($list[0]['is_mine']);
        $this->assertFalse($list[1]['is_mine']);
        $this->assertSame(['id' => $this->company->id, 'name' => 'Aqro Texnika MMC'], $list[1]['owner']);
        $this->assertArrayNotHasKey('operators', $list[1]);
        $this->getJson("/api/equipment/{$this->tractor->id}")->assertOk();
        $this->putJson("/api/equipment/{$this->tractor->id}", ['name' => 'Mine now'])->assertForbidden();
        $this->deleteJson("/api/equipment/{$this->tractor->id}")->assertForbidden();
        $own->delete();

        $id = $this->postJob();
        Notification::assertSentTo([$this->company, $op], TractorJobNotification::class, fn ($n) => $n->type === 'tractor_job_nearby');

        Sanctum::actingAs($op);
        $job = collect($this->getJson('/api/tractor-jobs/nearby')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertTrue($job['can_take']);
        $this->assertSame($this->tractor->id, $job['matching_equipment'][0]['id']);

        $this->postJson("/api/tractor-jobs/{$id}/take")->assertOk()
            ->assertJsonPath('data.my_role', 'operator')
            ->assertJsonPath('data.operator_pay', 0);
        $booking = Booking::find($id);
        $this->assertSame($this->company->id, $booking->provider_id);
        $this->assertSame($op->id, $booking->operator_id);
        $this->assertSame($this->tractor->id, $booking->equipment_id);
        $this->assertSame(0.0, (float) $booking->operator_rate_per_ha);
        Notification::assertSentTo($this->company, TractorJobNotification::class, fn ($n) => $n->type === 'tractor_job_taken_by_crew' && $n->params['name'] === $op->name);

        Sanctum::actingAs($this->company);
        $this->getJson("/api/bookings/{$id}")->assertOk()
            ->assertJsonPath('data.my_role', 'provider')
            ->assertJsonPath('data.operator.id', $op->id);
    }

    public function test_a_driver_cannot_take_two_jobs_on_the_same_days(): void
    {
        $this->tractorOf($this->company);
        $op = $this->operator();
        $this->addCrew($op);
        $first = $this->postJob(1);
        $second = $this->postJob(2);
        $third = $this->postJob(1);

        Sanctum::actingAs($op);
        $day = $this->postJson("/api/tractor-jobs/{$first}/take")->assertOk()->json('data.start_date');
        // The other tractor is free that day, the driver isn't: the next day.
        $this->assertSame(now()->addMonth()->addDay()->toDateString(), $this->postJson("/api/tractor-jobs/{$second}/take")->assertOk()->json('data.start_date'));
        $this->assertSame(now()->addMonth()->toDateString(), $day);
        $this->postJson("/api/tractor-jobs/{$third}/take")->assertUnprocessable()->assertJsonPath('errors.code.0', 'operator_busy');
    }

    public function test_the_operator_can_leave_a_tractor(): void
    {
        $op = $this->operator();
        $this->addCrew($op);

        Sanctum::actingAs($op);
        $this->deleteJson("/api/equipment/{$this->tractor->id}/assignment")->assertNoContent();
        $this->deleteJson("/api/equipment/{$this->tractor->id}/assignment")->assertNotFound();
        $this->getJson('/api/equipment')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/equipment/{$this->tractor->id}")->assertForbidden();

        Sanctum::actingAs($this->company);
        $this->getJson('/api/crew')->assertJsonCount(0, 'data');
    }

    public function test_removing_the_last_tractor_removes_them_from_the_crew(): void
    {
        $second = $this->tractorOf($this->company);
        $op = $this->operator();
        $this->addCrew($op);

        $this->putJson("/api/crew/{$op->id}", ['equipment_ids' => [$second->id]])->assertOk()->assertJsonPath('data.equipment_ids', [$second->id]);
        $this->putJson("/api/crew/{$op->id}", ['equipment_ids' => []])->assertOk()->assertJsonPath('data.equipment_ids', []);
        $this->getJson('/api/crew')->assertJsonCount(0, 'data');
        $this->putJson("/api/crew/{$op->id}", ['all' => true])->assertNotFound();

        $this->addCrew($op);
        $this->deleteJson("/api/crew/{$op->id}")->assertNoContent();
        $this->getJson('/api/crew')->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('equipment_operators', 0);
    }

    public function test_an_operator_not_assigned_cannot_use_the_tractor(): void
    {
        $op = $this->operator();
        $id = $this->postJob();

        Sanctum::actingAs($op);
        $job = collect($this->getJson('/api/tractor-jobs/nearby')->json('data'))->firstWhere('id', $id);
        $this->assertFalse($job['can_take']);
        $this->assertSame('no_tractor', $job['cannot_take_reason']);
        $this->postJson("/api/tractor-jobs/{$id}/take", ['equipment_id' => $this->tractor->id])->assertUnprocessable()->assertJsonValidationErrors('equipment_id');
        $this->getJson("/api/equipment/{$this->tractor->id}")->assertForbidden();

        // Another company can't touch my crew.
        $this->addCrew($op);
        Sanctum::actingAs($this->owner(OwnerProfile::COMPANY));
        $this->putJson("/api/crew/{$op->id}", ['all' => true])->assertNotFound();
        $this->deleteJson("/api/crew/{$op->id}")->assertNotFound();
    }
}
