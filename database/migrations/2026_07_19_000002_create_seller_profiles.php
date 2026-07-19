<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A supplier's (təchizatçı) business identity. One per user. The minimal set
 * collected at registration: a trading name, an optional VÖEN (taxpayer id), and
 * the product types they sell. The heavier compliance/payout data (IBAN, legal
 * form, registered address, licenses) is deferred to a later "verify to sell"
 * step — see memory/fermachi-seller-legal-requirements.
 *
 * `category_seller_profile` links the profile to top-level Goods categories.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('business_name');
            $table->string('voen', 20)->nullable();   // AZ taxpayer id (10 digits); required before the first sale
            $table->timestamps();
        });

        Schema::create('category_seller_profile', function (Blueprint $table) {
            $table->foreignId('seller_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->unique(['seller_profile_id', 'category_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('category_seller_profile');
        Schema::dropIfExists('seller_profiles');
    }
};
