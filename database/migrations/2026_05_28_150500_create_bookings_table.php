<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Unified transaction record. `kind=booking` is a scheduled rental/service
        // job; `kind=order` is a goods purchase (quantity-based, no scheduling/operator).
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 16)->unique();
            $table->string('kind')->default('booking'); // App\Enums\BookingKind

            $table->foreignId('customer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('provider_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('listing_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('farm_id')->nullable()->constrained()->nullOnDelete();

            $table->string('status')->default('pending');
            // pending | accepted | declined | scheduled | in_progress | completed | cancelled

            $table->timestamp('requested_at')->useCurrent();
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            // Scheduled-job measures (rental/service).
            $table->decimal('estimated_hectares', 10, 2)->nullable();
            $table->decimal('actual_hectares', 10, 2)->nullable();
            $table->unsignedSmallInteger('estimated_hours')->nullable();
            $table->unsignedSmallInteger('actual_hours')->nullable();

            // Goods-order measures.
            $table->decimal('quantity', 12, 2)->nullable();
            $table->decimal('unit_price', 12, 2)->nullable(); // snapshot of listing price

            $table->decimal('quoted_price', 12, 2)->nullable();
            $table->decimal('final_price', 12, 2)->nullable();
            $table->string('currency', 3)->default('AZN');

            // Generic job/delivery location (defaults from farm when one is given).
            $table->decimal('location_lat', 10, 7)->nullable();
            $table->decimal('location_lng', 10, 7)->nullable();
            $table->string('location_address')->nullable();

            $table->text('notes')->nullable();
            $table->text('completion_notes')->nullable();
            $table->text('cancellation_reason')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index('kind');
            $table->index('customer_id');
            $table->index('provider_id');
            $table->index('listing_id');
            $table->index('scheduled_for');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bookings');
    }
};
