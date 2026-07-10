<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Production "sectors" a member farms in (Crop Production, Horticulture, Dairy,
 * Poultry, Aquaculture, Apiculture ...). Picked during the registration wizard
 * and attached to the təsərrüfat (Farm) it auto-creates. A fixed, seeded
 * taxonomy like `categories`; `farm_sector` links a farm to many sectors.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sectors', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();      // stable English key (crop-production)
            $table->string('name');                // Azerbaijani display name
            $table->string('icon')->nullable();    // Material Community Icons glyph name
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('is_active');
        });

        Schema::create('farm_sector', function (Blueprint $table) {
            $table->foreignId('farm_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sector_id')->constrained()->cascadeOnDelete();
            $table->unique(['farm_id', 'sector_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farm_sector');
        Schema::dropIfExists('sectors');
    }
};
