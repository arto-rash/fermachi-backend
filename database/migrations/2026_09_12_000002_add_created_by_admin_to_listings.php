<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which listings staff posted on somebody's behalf.
 *
 * Deliberately not folded into `listings.source`: that enum says where a row
 * came from (Fermachi vs a partner import) and `scopeNative()` plus every admin
 * screen depend on its meaning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->foreignId('created_by_admin_id')->nullable()->after('approved_by')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by_admin_id');
        });
    }
};
