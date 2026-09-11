<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A sale: a named, dated auction that many lots belong to, the way Ritchie
 * Bros runs one. The event is what the countdown counts down to ("Hərraca
 * qədər") and what a buyer plans around; its lots take bids from the day they
 * are approved and all close on the sale date, a minute apart.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auction_events', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            // Where the machines stand and can be inspected before the sale.
            $table->string('location')->nullable();
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('photo_url', 2048)->nullable();
            $table->string('status', 20)->default('draft');
            // The sale itself. Bidding is open from approval; `starts_at` is the
            // day the room opens and `ends_at` the moment the first lot falls.
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            // Lots close this many seconds apart so the endgame is bid-able
            // rather than a hundred lots falling on the same second.
            $table->unsignedSmallInteger('lot_interval_seconds')->default(60);
            // Viewing days before the sale, as free text ("14-15 Noyabr, 10:00-17:00").
            $table->string('inspection_note')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('ends_at');
            $table->index(['status', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auction_events');
    }
};
