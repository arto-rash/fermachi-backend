<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tractor-side account types (FLOWS.md "Traktor işi"): Texnika sahibi and
 * Operator, beside the existing farmer/seller flags. Both need an admin's
 * approval, tracked per type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_tractor_owner')->default(false)->after('is_seller');
            $table->boolean('is_operator')->default(false)->after('is_tractor_owner');
            $table->string('owner_status', 16)->default('none')->after('is_operator');
            $table->timestamp('owner_reviewed_at')->nullable()->after('owner_status');
            $table->string('owner_rejection_reason', 500)->nullable()->after('owner_reviewed_at');
            $table->string('operator_status', 16)->default('none')->after('owner_rejection_reason');
            $table->timestamp('operator_reviewed_at')->nullable()->after('operator_status');
            $table->string('operator_rejection_reason', 500)->nullable()->after('operator_reviewed_at');
            $table->index('owner_status');
            $table->index('operator_status');
        });

        // Members who already own a tractor (registered equipment or a tractor
        // listing) are owners already: grandfathered in as approved.
        $tractorId = DB::table('categories')->where('slug', 'tractor')->value('id');
        if ($tractorId) {
            $ids = DB::table('equipment')->where('category_id', $tractorId)->where('is_active', true)->pluck('user_id')
                ->merge(DB::table('listings')->where('category_id', $tractorId)->whereNull('deleted_at')->whereNotNull('provider_id')->pluck('provider_id'))
                ->unique()->values();
            if ($ids->isNotEmpty()) {
                DB::table('users')->whereIn('id', $ids)->update([
                    'is_tractor_owner' => true, 'owner_status' => 'approved', 'owner_reviewed_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['owner_status']);
            $table->dropIndex(['operator_status']);
            $table->dropColumn([
                'is_tractor_owner', 'is_operator', 'owner_status', 'owner_reviewed_at', 'owner_rejection_reason',
                'operator_status', 'operator_reviewed_at', 'operator_rejection_reason',
            ]);
        });
    }
};
