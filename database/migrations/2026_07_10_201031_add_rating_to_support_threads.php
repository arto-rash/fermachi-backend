<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('support_threads', function (Blueprint $table) {
            $table->timestamp('resolved_at')->nullable()->after('status');
            $table->unsignedTinyInteger('rating')->nullable()->after('resolved_at');
            $table->text('feedback')->nullable()->after('rating');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('support_threads', function (Blueprint $table) {
            $table->dropColumn(['resolved_at', 'rating', 'feedback']);
        });
    }
};
