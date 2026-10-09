<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\TractorDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The demo seed (migrate:fresh --seed) leaves the tractor side with something
 * real in every stage, and a second run adds nothing.
 */
class TractorDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_stage_is_seeded_once(): void
    {
        $this->seed(DatabaseSeeder::class);

        $jobs = Booking::where('kind', 'tractor_job')->get();
        $stages = $jobs->map->tractorStage()->countBy()->all();
        foreach (['open', 'needs_operator', 'awaiting_funding', 'ready', 'in_progress', 'awaiting_confirmation', 'completed', 'cancelled'] as $stage) {
            $this->assertArrayHasKey($stage, $stages, "no $stage job");
        }

        // The settled one adds up: 704 billed, 96 back, 70.4 + 88 + 545.6.
        $settled = $jobs->first(fn ($b) => $b->tractorStage() === 'completed' && $b->completed_at->isAfter(now()->subMonths(2)));
        $p = Payment::where('booking_id', $settled->id)->sole();
        $this->assertEquals(96, (float) $p->refunded_amount);
        $this->assertEquals(704, round((float) $p->commission_amount + (float) $p->operator_payout_amount + (float) $p->payout_amount, 2));

        // Who to sign in as.
        $operator = User::where('email', 'uzv4@fermachi.test')->sole();
        $this->assertTrue($operator->isApprovedOperator());
        $this->assertTrue(User::where('email', 'uzv3@fermachi.test')->sole()->isApprovedOwner());
        $this->assertSame(2, User::where('owner_status', 'pending')->orWhere('operator_status', 'pending')->count());

        // The owner's screens have data behind them.
        Sanctum::actingAs(User::where('email', 'uzv3@fermachi.test')->sole());
        $this->getJson('/api/tractor-jobs/nearby')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/owner/planning')->assertOk();
        Sanctum::actingAs($operator);
        $this->getJson('/api/operator-invites')->assertOk()->assertJsonPath('data.0.status', 'pending');

        $count = $jobs->count();
        $this->seed(TractorDemoSeeder::class);
        $this->assertSame($count, Booking::where('kind', 'tractor_job')->count());
    }
}
