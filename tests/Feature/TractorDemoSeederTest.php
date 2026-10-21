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
        foreach (['open', 'awaiting_funding', 'ready', 'in_progress', 'awaiting_confirmation', 'completed', 'cancelled'] as $stage) {
            $this->assertArrayHasKey($stage, $stages, "no $stage job");
        }

        // The settled one adds up: 11 ha × 67 = 737 billed of 837.5, 100.5 back, 73.7 + 663.3.
        $settled = $jobs->first(fn ($b) => $b->tractorStage() === 'completed' && $b->completed_at->isAfter(now()->subMonths(2)));
        $p = Payment::where('booking_id', $settled->id)->sole();
        $this->assertEquals(100.5, (float) $p->refunded_amount);
        $this->assertEquals(0, (float) $p->operator_payout_amount);
        $this->assertEquals(737, round((float) $p->commission_amount + (float) $p->payout_amount, 2));

        // Who to sign in as.
        $driver = User::where('email', 'uzv4@fermachi.test')->sole();
        $this->assertTrue($driver->isApprovedOwner());
        $this->assertTrue(User::where('email', 'uzv3@fermachi.test')->sole()->isApprovedOwner());
        $this->assertSame(2, User::where('owner_status', 'pending')->orWhere('operator_status', 'pending')->count());

        // The owner's screens have data behind them.
        Sanctum::actingAs(User::where('email', 'uzv3@fermachi.test')->sole());
        $this->getJson('/api/tractor-jobs/nearby')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/owner/planning')->assertOk();
        // Signed up as a driver, no tractor yet: sees the jobs, can't take them.
        Sanctum::actingAs($driver);
        $this->getJson('/api/tractor-jobs/nearby')->assertOk()->assertJsonPath('data.0.cannot_take_reason', 'no_tractor');

        $count = $jobs->count();
        $this->seed(TractorDemoSeeder::class);
        $this->assertSame($count, Booking::where('kind', 'tractor_job')->count());
    }
}
