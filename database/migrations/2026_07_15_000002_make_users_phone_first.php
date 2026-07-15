<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Identity moves from email to phone.
 *
 * Email survives on every existing row and stays unique, it just stops being
 * required: it is now an optional contact field a member may fill in later.
 * Postgres allows any number of NULLs in a unique index, so the constraint
 * needs no change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email', 255)->nullable()->change();
            $table->timestamp('phone_verified_at')->nullable()->after('phone');
        });

        // Existing members registered under the email regime and were never
        // asked to prove their phone. Locking every one of them out of ordering
        // and selling would be worse than trusting the number they already gave
        // us, so the numbers on file are grandfathered in. Rows with no phone
        // are deliberately left unverified: they cannot sign in until an admin
        // adds one, and they should not transact meanwhile.
        DB::table('users')
            ->whereNotNull('phone')
            ->whereNull('phone_verified_at')
            ->update(['phone_verified_at' => now()]);
    }

    public function down(): void
    {
        // email is NOT NULL again on the way back, so anything registered
        // phone-only needs a placeholder to satisfy the constraint.
        DB::table('users')
            ->whereNull('email')
            ->update(['email' => DB::raw("'user_' || id || '@fermachi.invalid'")]);

        Schema::table('users', function (Blueprint $table) {
            $table->string('email', 255)->nullable(false)->change();
            $table->dropColumn('phone_verified_at');
        });
    }
};
