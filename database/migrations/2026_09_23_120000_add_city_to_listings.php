<?php

use App\Support\Cities;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The city or district a listing is in (a slug from config/cities.php).
 *
 * Coordinates alone gave buyers nothing to read ("40.68, 46.36") and goods had
 * no location at all. Existing located listings are backfilled with the
 * nearest place so they show a city from day one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->string('city', 40)->nullable()->after('currency');
            $table->index('city');
        });

        DB::table('listings')
            ->whereNotNull('current_lat')
            ->whereNotNull('current_lng')
            ->orderBy('id')
            ->select(['id', 'current_lat', 'current_lng'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $city = Cities::nearest((float) $row->current_lat, (float) $row->current_lng);
                    if ($city !== null) {
                        DB::table('listings')->where('id', $row->id)->update(['city' => $city]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropIndex(['city']);
            $table->dropColumn('city');
        });
    }
};
