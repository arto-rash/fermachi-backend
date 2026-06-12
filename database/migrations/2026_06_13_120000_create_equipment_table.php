<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A piece of machinery a user owns (tractor, drone, sprayer, …). Owning
        // matching equipment is what now lets a user take on a category's job,
        // and is how nearby open-request notifications are targeted.
        Schema::create('equipment', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            // The equipment TYPE, modelled as a `rental` category (tractor,
            // drone, harvester…). Null when the user picked "Other" and typed a
            // free-text label into `type_other`.
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('type_other', 80)->nullable();

            $table->string('name', 120);
            $table->string('serial_number', 120)->nullable();

            // GPS: real telematics is per-OEM (John Deere Operations Center, CNH
            // AFS Connect, …) and not wired yet, so new equipment starts as
            // "coming_soon". last_* hold a manual / last-known position.
            $table->string('tracking_status', 20)->default('coming_soon'); // coming_soon | manual | live
            $table->decimal('last_lat', 10, 7)->nullable();
            $table->decimal('last_lng', 10, 7)->nullable();
            $table->timestamp('last_location_at')->nullable();

            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index('user_id');
            $table->index('category_id');
        });

        // The service functions a machine can perform (plowing, spraying, …),
        // each referencing a `service` category. Drives capability matching for
        // service-category jobs ("a tractor that can do plowing").
        Schema::create('equipment_function', function (Blueprint $table) {
            $table->id();
            $table->foreignId('equipment_id')->constrained('equipment')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('categories')->cascadeOnDelete();
            $table->unique(['equipment_id', 'category_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_function');
        Schema::dropIfExists('equipment');
    }
};
