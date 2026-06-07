<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('farms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('address')->nullable();
            $table->string('region')->nullable();
            $table->string('country', 2)->nullable();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->decimal('size_hectares', 10, 2)->nullable();
            $table->jsonb('boundary')->nullable(); // GeoJSON Polygon traced on the map
            $table->string('primary_crop')->nullable();
            $table->string('soil_type')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['latitude', 'longitude']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('farms');
    }
};
