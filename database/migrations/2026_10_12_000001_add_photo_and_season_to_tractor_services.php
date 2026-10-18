<?php

use Database\Seeders\TractorServiceSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * E · Tarla: each tractor work gets a photo (admin-uploaded; the apps fall back
 * to a bundled one) and the months it is in season, for the home row
 * "Mövsümün işləri". Existing works get the default seasons once; deploys
 * never seed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tractor_services', function (Blueprint $table) {
            $table->string('image_url', 512)->nullable()->after('icon');
            $table->json('season_months')->nullable()->after('image_url');
        });

        $ids = DB::table('categories')->whereIn('slug', array_keys(TractorServiceSeeder::SEASONS))->pluck('id', 'slug');
        foreach (TractorServiceSeeder::SEASONS as $slug => $months) {
            if (isset($ids[$slug])) {
                DB::table('tractor_services')->where('category_id', $ids[$slug])->whereNull('season_months')
                    ->update(['season_months' => json_encode($months)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('tractor_services', function (Blueprint $table) {
            $table->dropColumn(['image_url', 'season_months']);
        });
    }
};
