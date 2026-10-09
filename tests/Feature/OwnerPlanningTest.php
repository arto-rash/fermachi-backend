<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Booking;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\User;
use Database\Seeders\CatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Tractor jobs, phase 6 (FLOWS.md "Traktor işi" → Planning): the owner's
 * year. The economics must match the founder's sheet: şum at 67 ₼/ha nets
 * 67 − 35 (fuel) − 8 (operator) − 6.7 (10%) = 17.3 ₼/ha.
 */
class OwnerPlanningTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected Equipment $tractor;

    protected int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->seed(CatalogSeeder::class);
        $this->year = (int) now('Asia/Baku')->year;
        $this->owner = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved']);
        // Ganja, 50 km, does şum (no own rate yet) and nothing else.
        $this->tractor = Equipment::factory()->create([
            'user_id' => $this->owner->id, 'category_id' => Category::where('slug', 'tractor')->value('id'),
            'base_lat' => 40.6828, 'base_lng' => 46.3606, 'service_radius_km' => 50,
        ]);
        $this->tractor->functions()->attach($this->cat('primary-ploughing'), ['price_per_ha' => null]);
    }

    private function member(array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['phone_verified_at' => now()]);
        $u->assignRole(UserRole::Member->value);

        return $u;
    }

    private function cat(string $slug): int
    {
        return Category::where('slug', $slug)->value('id');
    }

    /** A tractor job straight in the database (the flow is tested elsewhere). */
    private function job(array $attrs): Booking
    {
        $customer = $this->member();
        $month = $attrs['month'] ?? 4;
        $year = $attrs['year'] ?? $this->year;
        unset($attrs['month'], $attrs['year']);
        $date = sprintf('%d-%02d-10', $year, $month);

        return Booking::factory()->create($attrs + [
            'kind' => 'tractor_job',
            'status' => 'pending',
            'customer_id' => $customer->id,
            'provider_id' => null,
            'listing_id' => null,
            'category_id' => $this->cat('primary-ploughing'),
            'location_lat' => 40.70,
            'location_lng' => 46.40,
            'estimated_hectares' => 10,
            'window_start' => $date,
            'window_end' => sprintf('%d-%02d-20', $year, $month),
            'start_date' => $date,
            'end_date' => $date,
        ]);
    }

    private function plan(?int $year = null): array
    {
        Sanctum::actingAs($this->owner);

        return $this->getJson('/api/owner/planning'.($year ? "?year=$year" : ''))->assertOk()->json('data');
    }

    private function sum(array $plan): array
    {
        return collect($plan['services'])->firstWhere('slug', 'primary-ploughing');
    }

    public function test_the_economics_match_the_founders_sheet(): void
    {
        $s = $this->sum($this->plan());
        $this->assertEquals(67, $s['price_per_ha']);
        $this->assertEquals(35, $s['fuel_cost_per_ha']);
        $this->assertEquals(8, $s['operator_per_ha']);
        $this->assertEquals(6.7, $s['commission_per_ha']);
        $this->assertEquals(17.3, $s['net_per_ha']);
        // Only the works my tractors do.
        $this->assertSame(['primary-ploughing'], array_column($this->plan()['services'], 'slug'));

        // With my own rate, that's the price.
        $this->tractor->functions()->updateExistingPivot($this->cat('primary-ploughing'), ['price_per_ha' => 64]);
        $s = $this->sum($this->plan());
        $this->assertEquals(64, $s['my_price_per_ha']);
        $this->assertEquals(14.6, $s['net_per_ha']); // 64 − 35 − 8 − 6.4
    }

    public function test_demand_counts_what_my_tractors_can_reach_and_do(): void
    {
        $other = $this->member(['is_tractor_owner' => true, 'owner_status' => 'approved']);
        $this->job(['month' => 4]); // open, near
        $this->job(['month' => 4, 'estimated_hectares' => 5.5]); // open, near
        $this->job(['month' => 4, 'location_lat' => 38.5, 'location_lng' => 48.8]); // too far
        $this->job(['month' => 4, 'category_id' => $this->cat('crop-spraying')]); // not my work
        $this->job(['month' => 6, 'status' => 'accepted', 'provider_id' => $other->id]); // won by someone else
        $this->job(['month' => 7, 'status' => 'scheduled', 'provider_id' => $this->owner->id, 'equipment_id' => $this->tractor->id, 'estimated_hectares' => 12.5]);
        $this->job(['month' => 9, 'status' => 'completed', 'year' => $this->year - 1, 'actual_hectares' => 8]); // last year
        $this->job(['month' => 5, 'status' => 'cancelled']); // gone
        $this->job(['month' => 2, 'status' => 'completed', 'provider_id' => $this->owner->id, 'actual_hectares' => 9]); // done this year

        $d = $this->sum($this->plan())['demand'];
        $this->assertEquals(15.5, $d['open'][3]); // April (index 3)
        $this->assertEquals(10, $d['won_by_others'][5]);
        $this->assertEquals(12.5, $d['mine'][6]);
        $this->assertEquals(8, $d['last_year'][8]);
        $this->assertEquals(9, $d['mine'][1]); // February, done
        $this->assertEquals(0, array_sum($d['open']) - 15.5);
    }

    public function test_capacity_is_booked_hectares_against_a_months_work(): void
    {
        $this->job(['month' => 7, 'status' => 'scheduled', 'provider_id' => $this->owner->id, 'equipment_id' => $this->tractor->id, 'estimated_hectares' => 120]);
        $t = $this->plan()['tractors'][0];
        // No ha/day set: the default 15 × 26 working days, marked as an estimate.
        $this->assertEquals(390, $t['capacity_per_month']);
        $this->assertTrue($t['ha_per_day_estimated']);
        $this->assertEquals(120, $t['booked'][6]);

        $this->tractor->update(['ha_per_day' => 25]);
        $t = $this->plan()['tractors'][0];
        $this->assertEquals(650, $t['capacity_per_month']);
        $this->assertFalse($t['ha_per_day_estimated']);
    }

    public function test_only_approved_owners_plan_and_only_near_years(): void
    {
        Sanctum::actingAs($this->member(['is_tractor_owner' => true, 'owner_status' => 'pending']));
        $this->getJson('/api/owner/planning')->assertForbidden();

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/owner/planning?year='.($this->year + 1))->assertOk()->assertJsonPath('data.year', $this->year + 1);
        $this->getJson('/api/owner/planning?year='.($this->year + 5))->assertUnprocessable();
    }
}
