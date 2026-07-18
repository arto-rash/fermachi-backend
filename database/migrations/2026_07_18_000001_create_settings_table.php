<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Generic key/value store for admin-editable site settings. First use: the
 * public contact block (phone, email, socials) surfaced across every client
 * and edited from /admin/settings. Seeded here because production deploys run
 * `migrate`, never `db:seed`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        DB::table('settings')->insert([
            'key' => 'contact',
            'value' => json_encode([
                'phone' => '+994 99 805 55 10',
                'email' => 'support@fermachi.com',
                'whatsapp' => '+994 99 805 55 10',
                'address' => 'Bakı, Azərbaycan',
                'socials' => [
                    // Real URLs are filled in from /admin/settings.
                    ['platform' => 'instagram', 'url' => ''],
                    ['platform' => 'facebook', 'url' => ''],
                ],
            ], JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
