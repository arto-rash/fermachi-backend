<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone', 32)->nullable()->unique()->after('email');
            $table->string('avatar_url')->nullable()->after('phone');
            $table->string('locale', 8)->default('en')->after('avatar_url');
            $table->string('country', 2)->nullable()->after('locale');
            $table->string('region')->nullable()->after('country');
            $table->decimal('home_lat', 10, 7)->nullable()->after('region');
            $table->decimal('home_lng', 10, 7)->nullable()->after('home_lat');
            $table->boolean('is_active')->default(true)->after('home_lng');
            $table->timestamp('suspended_at')->nullable()->after('is_active');
            $table->decimal('rating_avg', 3, 2)->default(0)->after('suspended_at');
            $table->unsignedInteger('rating_count')->default(0)->after('rating_avg');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'phone', 'avatar_url', 'locale', 'country', 'region',
                'home_lat', 'home_lng', 'is_active', 'suspended_at',
                'rating_avg', 'rating_count',
            ]);
        });
    }
};
