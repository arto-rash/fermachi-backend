<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A tractor job ordered for a place that isn't a saved farm can carry the
 * field the farmer drew on the map (GeoJSON Polygon), so the owner sees
 * exactly where to work. Farm jobs use the farm's own boundary.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->jsonb('location_boundary')->nullable()->after('location_address');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn('location_boundary');
        });
    }
};
