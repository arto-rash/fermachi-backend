<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SIMA (Azerbaijan's mobile e-signature) identity check.
 *
 * Browsing and ordinary selling stay on phone + password; bidding does not. A
 * bid is a binding commitment on machinery worth thousands, so the auction
 * section asks for a legally recognised identity behind it. `sima_ref` is the
 * certificate reference the provider returns, kept for the audit trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('sima_verified_at')->nullable()->after('phone_verified_at');
            $table->string('sima_ref', 64)->nullable()->after('sima_verified_at');
            $table->string('sima_name')->nullable()->after('sima_ref');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['sima_verified_at', 'sima_ref', 'sima_name']);
        });
    }
};
