<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            // Fee charged when the customer cancels an accepted job late
            // (inside the free-cancel window). Payable like a normal bill.
            $table->decimal('cancellation_fee', 12, 2)->nullable()->after('final_price');

            // Goods orders only: how the goods reach the buyer.
            // pickup → buyer collects, no fee; seller_delivery → seller brings
            // it for a fee they propose; platform → coming soon.
            $table->string('delivery_method', 20)->nullable()->after('cancellation_fee');
            $table->decimal('delivery_fee', 12, 2)->nullable()->after('delivery_method');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['cancellation_fee', 'delivery_method', 'delivery_fee']);
        });
    }
};
