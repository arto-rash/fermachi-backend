<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Legal docs become a structured list of numbered points: an optional lead
     * paragraph (`intro`) plus ordered `sections` (each {heading, body}). `body`
     * stays as the derived, rendered HTML so the public /privacy & /terms pages
     * and the lib/legal.ts fallback keep working unchanged.
     */
    public function up(): void
    {
        Schema::table('legal_documents', function (Blueprint $table) {
            $table->longText('intro')->nullable()->after('title');
            $table->json('sections')->nullable()->after('intro');
        });
    }

    public function down(): void
    {
        Schema::table('legal_documents', function (Blueprint $table) {
            $table->dropColumn(['intro', 'sections']);
        });
    }
};
