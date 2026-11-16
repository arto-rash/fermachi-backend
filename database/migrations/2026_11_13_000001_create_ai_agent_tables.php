<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Köməkçi (the AI agent): cards on assistant replies, and the actions those
 * cards stand for. An action only runs when the user taps Təsdiqlə.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_messages', function (Blueprint $table) {
            // Cards shown under a reply (order draft, job status, cancel draft).
            $table->json('meta')->nullable()->after('attachment_url');
        });

        Schema::create('ai_actions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ai_message_id')->nullable()->constrained('ai_messages')->nullOnDelete();
            $table->string('type', 20); // order | cancel
            $table->json('payload');
            $table->string('status', 20)->default('pending'); // pending | done | failed | expired
            $table->json('result')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_actions');
        Schema::table('ai_messages', function (Blueprint $table) {
            $table->dropColumn('meta');
        });
    }
};
