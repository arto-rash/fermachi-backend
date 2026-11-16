<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Köməkçi Pro: a 7-day free trial once per account, then a monthly card
 * subscription renewed from the card saved at the first payment.
 * `users.ai_premium_until` stays the one date that grants access.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('ai_trial_started_at')->nullable()->after('ai_premium_until');
        });

        Schema::create('ai_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('active'); // active | past_due | canceled | expired
            $table->string('card_uid')->nullable();
            $table->string('masked_pan', 32)->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'current_period_end']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_subscriptions');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ai_trial_started_at');
        });
    }
};
