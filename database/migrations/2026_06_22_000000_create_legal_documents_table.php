<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Privacy Policy + Terms of Service, editable by admins. One row per
     * (slug, locale); `body` holds sanitized HTML produced by the admin editor
     * and rendered on the public /privacy and /terms pages.
     */
    public function up(): void
    {
        Schema::create('legal_documents', function (Blueprint $table) {
            $table->id();
            $table->string('slug');      // terms | privacy
            $table->string('locale', 8); // az | en | ru
            $table->string('title');
            $table->longText('body');    // sanitized HTML
            $table->timestamps();

            $table->unique(['slug', 'locale']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_documents');
    }
};
