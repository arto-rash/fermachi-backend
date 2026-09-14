<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The visible part of a banner, kept as numbers rather than baked into the file.
 *
 * Cropping used to happen in the browser and only the result was uploaded, so
 * the original was gone and re-framing meant finding the file again. Storing
 * the rectangle instead means the whole picture stays on disk and the crop is
 * just a view of it: it can be reopened, widened, or undone at any time, and
 * nothing is re-encoded so quality never degrades.
 *
 * All four are fractions of the original (0..1). Null means no crop: show the
 * whole picture, which is what every banner from before this does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->decimal('crop_x', 6, 5)->nullable()->after('image_height');
            $table->decimal('crop_y', 6, 5)->nullable()->after('crop_x');
            $table->decimal('crop_w', 6, 5)->nullable()->after('crop_y');
            $table->decimal('crop_h', 6, 5)->nullable()->after('crop_w');
        });
    }

    public function down(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->dropColumn(['crop_x', 'crop_y', 'crop_w', 'crop_h']);
        });
    }
};
