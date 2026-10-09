<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tractor jobs (FLOWS.md "Traktor işi"): a booking of kind `tractor_job`
 * carries the farmer's date window and price range, then the accepted offer's
 * tractor, price and days, and later its operator. Owners' offers live in
 * job_offers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('provider_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('equipment_id')->constrained('equipment')->cascadeOnDelete();
            $table->decimal('price_per_ha', 10, 2);
            $table->date('start_date');
            $table->date('end_date');
            $table->boolean('self_operated')->default(false);
            $table->string('note', 1000)->nullable();
            $table->string('status', 16)->default('pending');
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
            $table->index(['booking_id', 'status']);
            $table->index(['provider_id', 'status']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->date('window_start')->nullable();
            $table->date('window_end')->nullable();
            $table->decimal('price_min_per_ha', 10, 2)->nullable();
            $table->decimal('price_max_per_ha', 10, 2)->nullable();
            $table->foreignId('accepted_offer_id')->nullable()->constrained('job_offers')->nullOnDelete();
            $table->foreignId('equipment_id')->nullable()->constrained('equipment')->nullOnDelete();
            $table->decimal('price_per_ha', 10, 2)->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('operator_rate_per_ha', 10, 2)->nullable();
            $table->timestamp('operator_assigned_at')->nullable();
            $table->timestamp('funding_due_at')->nullable();
            $table->json('reminders')->nullable();
            $table->date('proposed_start_date')->nullable();
            $table->date('proposed_end_date')->nullable();
            $table->foreignId('dates_proposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->index(['kind', 'status', 'window_start']);
            $table->index(['equipment_id', 'start_date']);
            $table->index(['operator_id', 'start_date']);
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['kind', 'status', 'window_start']);
            $table->dropIndex(['equipment_id', 'start_date']);
            $table->dropIndex(['operator_id', 'start_date']);
            $table->dropConstrainedForeignId('accepted_offer_id');
            $table->dropConstrainedForeignId('equipment_id');
            $table->dropConstrainedForeignId('operator_id');
            $table->dropConstrainedForeignId('dates_proposed_by');
            $table->dropColumn([
                'window_start', 'window_end', 'price_min_per_ha', 'price_max_per_ha', 'price_per_ha',
                'start_date', 'end_date', 'operator_rate_per_ha', 'operator_assigned_at', 'funding_due_at',
                'reminders', 'proposed_start_date', 'proposed_end_date',
            ]);
        });
        Schema::dropIfExists('job_offers');
    }
};
