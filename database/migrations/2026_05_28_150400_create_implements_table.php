<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('implements', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('category'); // tillage | seeding | harvest | transport | spraying
            $table->text('description')->nullable();
            $table->string('icon')->nullable();
            $table->timestamps();
        });

        Schema::create('implement_tractor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tractor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('implement_id')->constrained()->cascadeOnDelete();
            $table->boolean('is_owned')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tractor_id', 'implement_id']);
        });

        Schema::create('service_tractor', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tractor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->decimal('rate', 10, 2)->nullable();
            $table->timestamps();

            $table->unique(['tractor_id', 'service_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_tractor');
        Schema::dropIfExists('implement_tractor');
        Schema::dropIfExists('implements');
    }
};
