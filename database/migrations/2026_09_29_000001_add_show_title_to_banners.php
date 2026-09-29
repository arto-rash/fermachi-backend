<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the clients lay the banner's title over the picture.
 *
 * Designed banners carry their own headline in the artwork, and a caption on
 * top of it reads twice. The title is still kept as the picture's alt text.
 * Defaults on, so every banner from before this looks the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->boolean('show_title')->default(true)->after('title');
        });
    }

    public function down(): void
    {
        Schema::table('banners', function (Blueprint $table) {
            $table->dropColumn('show_title');
        });
    }
};
