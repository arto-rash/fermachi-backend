<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The texpasport's back side (FLOWS.md "Traktor işi" → Tractor approval).
 * Owners sent only the front, which misses half of what the admin checks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment', function (Blueprint $table) {
            $table->string('texpasport_back_path', 512)->nullable()->after('texpasport_path');
        });
    }

    public function down(): void
    {
        Schema::table('equipment', function (Blueprint $table) {
            $table->dropColumn('texpasport_back_path');
        });
    }
};
