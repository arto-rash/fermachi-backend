<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every tractor is checked by an admin (25 Oct 2026, FLOWS.md "Traktor işi"
 * → Tractor approval): the owner sends its texpasport, and only an approved
 * tractor can take jobs. Existing tractors are NOT grandfathered: they start
 * pending, so their owners add a texpasport and wait for review. Other
 * equipment types aren't reviewed and start approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment', function (Blueprint $table) {
            $table->string('texpasport_path', 512)->nullable()->after('photos');
            $table->string('approval_status', 16)->default('pending')->after('texpasport_path');
            $table->string('approval_reason')->nullable()->after('approval_status');
            $table->timestamp('reviewed_at')->nullable()->after('approval_reason');
            $table->index('approval_status');
        });

        Schema::table('payments', function (Blueprint $table) {
            // Cash tractor jobs: the farmer pays the owner directly, so our
            // commission_amount is a debt the owner owes us.
            $table->boolean('commission_owed')->default(false)->after('commission_amount');
        });

        $tractor = DB::table('categories')->where('slug', 'tractor')->value('id');
        DB::table('equipment')
            ->where(fn ($q) => $q->whereNull('category_id')->when($tractor, fn ($w) => $w->orWhere('category_id', '!=', $tractor)))
            ->update(['approval_status' => 'approved']);
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn('commission_owed');
        });
        Schema::table('equipment', function (Blueprint $table) {
            $table->dropIndex(['approval_status']);
            $table->dropColumn(['texpasport_path', 'approval_status', 'approval_reason', 'reviewed_at']);
        });
    }
};
