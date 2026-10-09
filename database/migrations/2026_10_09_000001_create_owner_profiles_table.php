<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A tractor owner's identity, apart from the supplier profile: a company
 * (name + VÖEN) or a person (FIN + ID card), and whether they drive their own
 * tractor (then the same form carries their licence, one review covers both).
 * Documents live on the private disk; admins see them through short-lived links.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('kind', 16)->default('company');
            $table->string('business_name', 160)->nullable();
            $table->string('voen', 20)->nullable();
            $table->string('fin', 16)->nullable();
            $table->string('id_document_path', 512)->nullable();
            $table->boolean('drives_self')->default(true);
            $table->timestamps();
        });

        Schema::table('operator_profiles', function (Blueprint $table) {
            $table->string('licence_document_path', 512)->nullable()->after('licence_photo_url');
        });

        // Owners who applied before this table existed kept their company on
        // the seller profile; carry it over (they drove nobody else's tractor
        // yet, so drives_self follows whether they were also an operator).
        $owners = DB::table('users')
            ->leftJoin('seller_profiles', 'seller_profiles.user_id', '=', 'users.id')
            ->where('users.is_tractor_owner', true)
            ->get(['users.id', 'users.is_operator', 'seller_profiles.business_name', 'seller_profiles.voen']);
        foreach ($owners as $o) {
            DB::table('owner_profiles')->insert([
                'user_id' => $o->id,
                'kind' => 'company',
                'business_name' => $o->business_name,
                'voen' => $o->voen,
                'drives_self' => (bool) $o->is_operator,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('operator_profiles', fn (Blueprint $table) => $table->dropColumn('licence_document_path'));
        Schema::dropIfExists('owner_profiles');
    }
};
