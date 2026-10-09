<?php

use Database\Seeders\TractorServiceSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The 16 tractor works and their reference economics. Seeded here because
 * deploys run `migrate`, never `db:seed` (CatalogSeeder repeats it on a fresh
 * database, where the roots don't exist yet when this runs).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tractor_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('reference_price_per_ha', 10, 2);
            $table->decimal('fuel_l_per_ha', 8, 2)->default(0);
            $table->decimal('operator_rate_per_ha', 10, 2)->nullable();
            $table->string('icon', 64)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        (new TractorServiceSeeder)->run();
    }

    public function down(): void
    {
        $ids = DB::table('categories')->whereIn('slug', TractorServiceSeeder::slugs())->get(['id', 'parent_id']);
        // Point anything filed under a removed work back at its root.
        foreach ($ids as $c) {
            if ($c->parent_id) {
                DB::table('listings')->where('category_id', $c->id)->update(['category_id' => $c->parent_id]);
                DB::table('bookings')->where('category_id', $c->id)->update(['category_id' => $c->parent_id]);
            }
        }
        Schema::dropIfExists('tractor_services');
        DB::table('equipment_function')->whereIn('category_id', $ids->pluck('id'))->delete();
        DB::table('categories')->whereIn('id', $ids->pluck('id'))->delete();
        DB::table('categories')->where('slug', TractorServiceSeeder::NEW_ROOT['slug'])->delete();
    }
};
