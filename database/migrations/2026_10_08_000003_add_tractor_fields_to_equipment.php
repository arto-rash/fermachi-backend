<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tractor is an `equipment` row of type tractor. It gains the details an
 * owner's fleet needs: identity, a base it works from and how far it travels,
 * and on the capability pivot, a price per hectare per work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment', function (Blueprint $table) {
            $table->string('make', 80)->nullable()->after('name');
            $table->string('model', 80)->nullable()->after('make');
            $table->unsignedSmallInteger('year')->nullable()->after('model');
            $table->unsignedSmallInteger('horsepower')->nullable()->after('year');
            $table->string('plate_number', 32)->nullable()->after('horsepower');
            $table->json('photos')->nullable()->after('plate_number');
            $table->decimal('base_lat', 10, 7)->nullable()->after('photos');
            $table->decimal('base_lng', 10, 7)->nullable()->after('base_lat');
            $table->unsignedSmallInteger('service_radius_km')->default(50)->after('base_lng');
            $table->decimal('ha_per_day', 8, 2)->nullable()->after('service_radius_km');
        });

        Schema::table('equipment_function', function (Blueprint $table) {
            $table->decimal('price_per_ha', 10, 2)->nullable();
            $table->decimal('ha_per_day', 8, 2)->nullable();
        });

        // Until an owner sets a base, a machine works from its owner's home.
        DB::statement('UPDATE equipment SET base_lat = users.home_lat, base_lng = users.home_lng
            FROM users WHERE users.id = equipment.user_id AND equipment.base_lat IS NULL');
    }

    public function down(): void
    {
        Schema::table('equipment_function', function (Blueprint $table) {
            $table->dropColumn(['price_per_ha', 'ha_per_day']);
        });
        Schema::table('equipment', function (Blueprint $table) {
            $table->dropColumn(['make', 'model', 'year', 'horsepower', 'plate_number', 'photos', 'base_lat', 'base_lng', 'service_radius_km', 'ha_per_day']);
        });
    }
};
