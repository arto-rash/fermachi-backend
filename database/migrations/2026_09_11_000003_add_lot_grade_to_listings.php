<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the buyer is actually buying. A machine, a donor for its parts, and a
 * dead weight of metal are three different markets with three different
 * audiences (see the platform brief), so the lot says which it is up front
 * rather than leaving it to the photos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->string('lot_grade', 16)->nullable()->after('sale_mode');
            $table->index('lot_grade');
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropIndex(['lot_grade']);
            $table->dropColumn('lot_grade');
        });
    }
};
