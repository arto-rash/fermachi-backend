<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The React Native app is retired and Expo push with it. Its device tokens
 * (`ExponentPushToken[...]`) can never be delivered to again, so drop them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('device_tokens')->where('token', 'like', 'ExponentPushToken[%')->delete();
    }

    public function down(): void
    {
        // Deleted tokens cannot be restored; nothing to do.
    }
};
