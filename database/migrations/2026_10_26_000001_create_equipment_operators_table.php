<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A company's drivers (FLOWS.md "Traktor işi" → Şirkət operatorları): which
 * operator may take jobs with which of its tractors. A company's crew is
 * everyone assigned to at least one of its tractors.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipment_operators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equipment_id')->constrained('equipment')->cascadeOnDelete();
            $table->foreignId('operator_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['equipment_id', 'operator_id']);
            $table->index('operator_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_operators');
    }
};
