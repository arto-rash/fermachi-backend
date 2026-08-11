<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Contact details for the sellers behind imported listings.
     *
     * A separate table rather than columns on `listings`: 17.7k products come
     * from 467 sellers, so the details would otherwise be duplicated ~38 times
     * each and have to be rewritten everywhere whenever a seller changes a
     * number. It also means one refresh pass is 467 requests, not 17.7k.
     */
    public function up(): void
    {
        Schema::create('partner_stores', function (Blueprint $table) {
            $table->id();
            $table->string('source')->default('tapagro')->index();
            $table->string('external_id');
            $table->string('name');
            // A list: the upstream field is a single number today, but values
            // do sometimes arrive with several separated by commas or slashes.
            $table->jsonb('phones')->nullable();
            $table->string('email')->nullable();
            $table->string('website')->nullable();
            $table->string('address')->nullable();
            $table->jsonb('delivery_cities')->nullable();
            $table->string('logo_url')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['source', 'external_id']);
        });

        Schema::table('listings', function (Blueprint $table) {
            // Which partner seller this listing belongs to. Plain string rather
            // than an FK: the listing import runs before the store pass, so the
            // store row may not exist yet, and a listing must never be dropped
            // because its seller has not been fetched.
            $table->string('external_store_id')->nullable()->after('external_store_name');
            $table->index(['source', 'external_store_id']);
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropIndex(['source', 'external_store_id']);
            $table->dropColumn('external_store_id');
        });

        Schema::dropIfExists('partner_stores');
    }
};
