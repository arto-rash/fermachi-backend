<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The "operator" role is gone: machinery owners run their own jobs, so a
 * separate assignee on a listing/booking no longer exists. Drop the now-unused
 * nullable `operator_id` columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('operator_id');
        });
        Schema::table('listings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('operator_id');
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }
};
