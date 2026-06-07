<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The single listable entity for the whole marketplace. A listing is a
        // tractor rental, a labor service, a sack of seed, etc. — distinguished
        // by `type` + `category_id`, with type-specific fields in `attributes`.
        Schema::create('listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('provider_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();

            $table->string('type'); // rental | service | goods (App\Enums\ListingType)
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status')->default('available'); // App\Enums\ListingStatus

            // Headline price + how it is metered.
            $table->decimal('price', 12, 2)->nullable();
            $table->string('price_unit')->nullable(); // App\Enums\PriceUnit
            $table->string('currency', 3)->default('AZN');

            // Location — only meaningful for located (rental/service) listings.
            $table->decimal('current_lat', 10, 7)->nullable();
            $table->decimal('current_lng', 10, 7)->nullable();
            $table->decimal('service_radius_km', 6, 2)->nullable();

            // Goods inventory.
            $table->decimal('quantity_available', 12, 2)->nullable();
            $table->string('unit')->nullable(); // kg | ton | sack | litre …

            $table->string('photo_url')->nullable();

            // Type-specific fields: make/model/horsepower (rental),
            // crew_size/skills (service), variety/grade (goods), …
            $table->jsonb('attributes')->nullable();

            $table->decimal('rating_avg', 3, 2)->default(0);
            $table->unsignedInteger('rating_count')->default(0);

            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
            $table->index('provider_id');
            $table->index('category_id');
            $table->index('type');
            $table->index(['current_lat', 'current_lng']);
        });

        // GIN index for attribute filtering (e.g. min horsepower on rentals).
        DB::statement('CREATE INDEX listings_attributes_gin ON listings USING gin (attributes)');
    }

    public function down(): void
    {
        Schema::dropIfExists('listings');
    }
};
