<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Adds (a) a `photos` array so a listing can carry several images and
     * (b) an admin moderation workflow. Existing listings are grandfathered in as
     * `approved` (default) and their single photo is migrated into the array.
     */
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->jsonb('photos')->nullable();
            // Default 'approved' so existing rows stay public; the API sets new
            // and edited listings to 'pending' explicitly.
            $table->string('approval_status')->default('approved');
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('rejection_reason')->nullable();
            $table->index('approval_status');
        });

        DB::statement("UPDATE listings SET photos = jsonb_build_array(photo_url) WHERE photo_url IS NOT NULL AND photos IS NULL");
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['photos', 'approval_status', 'approved_at', 'rejection_reason']);
        });
    }
};
