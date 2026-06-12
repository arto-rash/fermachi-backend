<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            // Platform's cut of this payment and the provider's net payout
            // (amount − commission). Recorded at charge time.
            $table->decimal('commission_amount', 12, 2)->nullable()->after('amount');
            $table->decimal('payout_amount', 12, 2)->nullable()->after('commission_amount');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['commission_amount', 'payout_amount']);
        });
    }
};
