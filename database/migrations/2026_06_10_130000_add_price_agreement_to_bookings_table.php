<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            // Price negotiation: `quoted_price` is the live proposal, these three
            // record who proposed it and the locked-in agreement both sides made.
            $table->decimal('agreed_price', 12, 2)->nullable()->after('quoted_price');
            $table->foreignId('price_proposed_by')->nullable()->after('agreed_price')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('price_agreed_at')->nullable()->after('price_proposed_by');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('price_proposed_by');
            $table->dropColumn(['agreed_price', 'price_agreed_at']);
        });
    }
};
