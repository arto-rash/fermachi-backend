<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An owner's invitation to an operator to drive a won tractor job, at a pay
 * per hectare (FLOWS.md "Traktor işi" → Operator). One pending invite per job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_invites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('operator_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('rate_per_ha', 10, 2);
            // pending | accepted | declined | expired | cancelled
            $table->string('status', 16)->default('pending');
            $table->timestamp('expires_at');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['operator_id', 'status']);
            $table->index(['booking_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_invites');
    }
};
