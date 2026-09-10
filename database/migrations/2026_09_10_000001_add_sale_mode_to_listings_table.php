<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a listing is sold. `fixed` is the ordinary priced listing; `auction`
 * marks a lot that is sold to the highest bidder and carries its live state in
 * the `auctions` table. Auction lots stay out of the ordinary marketplace feed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->string('sale_mode', 10)->default('fixed')->after('type');
            $table->index('sale_mode');
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropIndex(['sale_mode']);
            $table->dropColumn('sale_mode');
        });
    }
};
