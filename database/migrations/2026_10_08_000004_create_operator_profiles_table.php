<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Operator working profiles and the machine types each operator drives. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('experience_years')->nullable();
            $table->string('licence_number', 64)->nullable();
            $table->string('licence_photo_url', 2048)->nullable();
            $table->text('bio')->nullable();
            $table->decimal('home_lat', 10, 7)->nullable();
            $table->decimal('home_lng', 10, 7)->nullable();
            $table->unsignedSmallInteger('radius_km')->default(50);
            $table->boolean('is_available')->default(true);
            $table->decimal('min_rate_per_ha', 10, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('operator_machine_types', function (Blueprint $table) {
            $table->foreignId('operator_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->primary(['operator_profile_id', 'category_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_machine_types');
        Schema::dropIfExists('operator_profiles');
    }
};
