<?php

use App\Models\Category;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Çizel goes from 26 to 60 ₼/ha. Jobs still open (waiting for a driver or
 * under way) move to the new price too; finished and cancelled ones keep the
 * price they had.
 */
return new class extends Migration
{
    private const OPEN = ['pending', 'accepted', 'scheduled', 'in_progress'];

    public function up(): void
    {
        $this->setPrice(60);
    }

    public function down(): void
    {
        $this->setPrice(26);
    }

    private function setPrice(int $perHa): void
    {
        $id = Category::where('slug', 'chisel')->value('id');
        if ($id === null) {
            return;
        }
        DB::table('tractor_services')->where('category_id', $id)->update(['reference_price_per_ha' => $perHa]);
        $open = DB::table('bookings')->where('category_id', $id)->whereIn('status', self::OPEN);
        (clone $open)->whereNotNull('offered_price_per_ha')->update(['offered_price_per_ha' => $perHa]);
        (clone $open)->whereNotNull('price_per_ha')->update(['price_per_ha' => $perHa]);
    }
};
