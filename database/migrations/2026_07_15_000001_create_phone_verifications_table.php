<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time codes proving somebody holds a phone number.
 *
 * Rows exist before the user does: registration verifies the number first and
 * only creates the account once it is proven, so an abandoned signup never
 * squats a phone number. `token` is the short-lived proof handed back after a
 * correct code and consumed by register / password reset.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('phone_verifications', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 20);
            // register | password_reset – a token is only good for the purpose
            // it was issued for.
            $table->string('purpose', 24)->default('register');
            // Hashed: a leaked database must not hand out live codes.
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->string('token', 80)->nullable()->unique();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();

            // Lookup of the live code for a number, and the rate-limit counts.
            $table->index(['phone', 'purpose']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('phone_verifications');
    }
};
