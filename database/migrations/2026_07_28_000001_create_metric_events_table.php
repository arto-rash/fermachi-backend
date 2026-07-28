<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Raw analytics events. One narrow append-only table instead of counters:
//  - type=visit      a session start on a client (web / mobile / lp)
//  - type=heartbeat  the same client still active (fuels the "live" count)
//  - type=listing_view  a listing detail was opened (recorded server-side)
// Buckets/aggregates are computed at read time by the admin stats endpoints.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('metric_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            // Anonymous client-generated id; survives logins, so uniques and
            // the live count also cover logged-out traffic.
            $table->string('visitor_id', 64)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('listing_id')->nullable()->constrained()->nullOnDelete();
            $table->string('platform', 10)->nullable(); // web | mobile | lp
            $table->timestamp('created_at')->useCurrent();

            $table->index(['type', 'created_at']);
            $table->index(['listing_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('metric_events');
    }
};
