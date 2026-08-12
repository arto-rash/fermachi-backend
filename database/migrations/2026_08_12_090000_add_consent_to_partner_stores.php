<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Record why we hold a partner seller's contact details.
 *
 * Tapagro's sellers publish theirs on their own store pages, so the basis is
 * the public catalogue. Sellers imported from elsewhere are here because they
 * gave permission directly, and that permission is the only thing that makes
 * publishing their number legitimate. Writing it on the row means the reason
 * survives the person who knew it, and `tapaz:purge` can act on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_stores', function (Blueprint $table) {
            $table->string('consent_basis')->nullable()->after('synced_at');
            $table->timestamp('consent_recorded_at')->nullable()->after('consent_basis');
            // Contact details are dropped after this instant. Null means the
            // details stand until someone removes them.
            $table->timestamp('contact_expires_at')->nullable()->after('consent_recorded_at');
        });
    }

    public function down(): void
    {
        Schema::table('partner_stores', function (Blueprint $table) {
            $table->dropColumn(['consent_basis', 'consent_recorded_at', 'contact_expires_at']);
        });
    }
};
