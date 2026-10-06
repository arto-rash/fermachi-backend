<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a listing last went (back) to the moderation queue, so the queue can
 * serve the longest-waiting submission first. Existing rows take updated_at,
 * the best record of their last edit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->timestamp('submitted_at')->nullable();
            $table->index(['approval_status', 'submitted_at']);
        });

        DB::table('listings')->update(['submitted_at' => DB::raw('COALESCE(updated_at, created_at)')]);
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropIndex(['approval_status', 'submitted_at']);
            $table->dropColumn('submitted_at');
        });
    }
};
