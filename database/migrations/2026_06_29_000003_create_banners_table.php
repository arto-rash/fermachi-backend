<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Admin-managed promotional banners shown as a carousel at the top of the
     * member dashboard: an image, an optional title laid over it, and an optional
     * link a tap/click navigates to (an in-app deep link or an external URL).
     */
    public function up(): void
    {
        Schema::create('banners', function (Blueprint $table) {
            $table->id();
            $table->string('title')->nullable();          // shown over the image
            $table->string('image_url');
            $table->string('link_url', 2048)->nullable();  // deep link or URL
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banners');
    }
};
