<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The 2026–2027 mechanisation tariffs (AZN/ha), from the founder's
 * "Mechanisation_service_tariffs_2026_2027.xlsx", 27 Oct 2026. Jobs already
 * posted keep the price the farmer saw (bookings.offered_price_per_ha).
 */
return new class extends Migration
{
    /** slug => [old price, new price] */
    private const PRICES = [
        'residue-mulching' => [22, 25],
        'primary-ploughing' => [67, 70],
        'second-ploughing' => [55, 60],
        'ripper' => [50, 50],
        'rotary-harrow' => [35, 40],
        'harrow' => [31, 31],
        'chisel' => [20, 26],
        'rotary-cultivator' => [47, 50],
        'ridging' => [23, 25],
        'cotton-sowing' => [20, 22],
        'cotton-resowing' => [20, 22],
        'cultivation' => [22, 22],
        'furrowing' => [16, 18],
        'tandem-disc' => [26, 30],
        'fertilizer-spreading' => [18, 20],
        'crop-spraying' => [15, 18],
    ];

    public function up(): void
    {
        $this->apply(1);
    }

    public function down(): void
    {
        $this->apply(0);
    }

    private function apply(int $column): void
    {
        $ids = DB::table('categories')->whereIn('slug', array_keys(self::PRICES))->pluck('id', 'slug');
        foreach (self::PRICES as $slug => $prices) {
            if (isset($ids[$slug])) {
                DB::table('tractor_services')->where('category_id', $ids[$slug])
                    ->update(['reference_price_per_ha' => $prices[$column], 'updated_at' => now()]);
            }
        }
    }
};
