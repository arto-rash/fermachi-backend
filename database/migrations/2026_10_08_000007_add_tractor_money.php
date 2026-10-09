<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tractor jobs, phase 4 (FLOWS.md "Traktor işi" → Money): the escrow splits
 * three ways, owners/operators who back out late get a strike, and a farmer
 * reviews the owner and the operator separately.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('operator_id')->nullable()->after('payee_id')->constrained('users')->nullOnDelete();
            $table->decimal('operator_payout_amount', 12, 2)->nullable()->after('payout_amount');
        });

        Schema::table('users', function (Blueprint $table) {
            // Late withdrawals from committed tractor jobs (shown to admins).
            $table->unsignedSmallInteger('tractor_strikes')->default(0);
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropUnique(['booking_id', 'reviewer_id']);
            $table->unique(['booking_id', 'reviewer_id', 'reviewee_id']);
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropUnique(['booking_id', 'reviewer_id', 'reviewee_id']);
            $table->unique(['booking_id', 'reviewer_id']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('tractor_strikes'));
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('operator_id');
            $table->dropColumn('operator_payout_amount');
        });
    }
};
