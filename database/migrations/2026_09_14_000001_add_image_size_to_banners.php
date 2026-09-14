<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The banner's own proportions, so the slot can follow the picture.
 *
 * A fixed slot centre-cropped every upload, which cost a 16:9 image a third of
 * its height. Knowing the size up front lets a client reserve the right box
 * before the image loads, so the page does not jump while it arrives.
 * Nullable: banners uploaded before this fall back to the default shape.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->unsignedSmallInteger('image_width')->nullable()->after('image_url');
            $table->unsignedSmallInteger('image_height')->nullable()->after('image_width');
        });
    }

    public function down(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->dropColumn(['image_width', 'image_height']);
        });
    }
};
