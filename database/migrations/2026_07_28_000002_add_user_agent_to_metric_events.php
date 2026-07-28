<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Keep the client's user agent on the event so "is this traffic real?" can be
// answered from the data instead of from server logs.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('metric_events', function (Blueprint $table) {
            $table->string('user_agent', 255)->nullable()->after('platform');
        });
    }

    public function down(): void
    {
        Schema::table('metric_events', function (Blueprint $table) {
            $table->dropColumn('user_agent');
        });
    }
};
