<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The uncropped source behind each entry in `photos`.
 *
 * Cropping writes a new file rather than a rectangle, because a listing photo
 * is read by six different renderers across two clients and none of them knows
 * about crop rectangles. Keeping the original means the crop can still be
 * reopened, widened or undone, and re-cropping always starts from the full
 * picture instead of degrading the last crop.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->json('photos_original')->nullable()->after('photos');
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropColumn('photos_original');
        });
    }
};
