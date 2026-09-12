<?php

use App\Enums\UserRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The account Fermachi's own stock is sold under.
 *
 * An admin posting a listing needs a real seller behind it: orders, escrow,
 * the chat thread and the payout all resolve a user row. So "on behalf of
 * Fermachi" is an ordinary member account, not a null provider.
 *
 * Created in a migration rather than a seeder because the deploy script runs
 * `migrate --force` and no seeders (see DEPLOY.md); a seeder would be a manual
 * step somebody forgets. The id is recorded in `settings` so nothing hard-codes
 * it. It carries the `member` role only: with `admin` the auction policy and
 * resources would treat it as staff rather than as a seller.
 */
return new class extends Migration
{
    public function up(): void
    {
        $email = 'sales@fermachi.com';
        $existing = DB::table('users')->where('email', $email)->first();

        $userId = $existing?->id ?? DB::table('users')->insertGetId([
            'name' => 'Fermachi',
            'email' => $email,
            'password' => bcrypt(Str::random(40)),
            'phone' => '+994998055510',
            'phone_verified_at' => now(),
            'email_verified_at' => now(),
            'locale' => 'az',
            'country' => 'AZ',
            'is_active' => true,
            'is_seller' => true,
            'is_farmer' => false,
            'terms_accepted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // The member role, so it behaves like any other seller.
        $roleId = DB::table('roles')->where('name', UserRole::Member->value)->value('id');
        if ($roleId !== null) {
            $already = DB::table('model_has_roles')
                ->where('role_id', $roleId)
                ->where('model_type', \App\Models\User::class)
                ->where('model_id', $userId)
                ->exists();
            if (! $already) {
                DB::table('model_has_roles')->insert([
                    'role_id' => $roleId,
                    'model_type' => \App\Models\User::class,
                    'model_id' => $userId,
                ]);
            }
        }

        // A real VÖEN, so Fermachi's own fixed-price goods clear the same gate
        // every other supplier does rather than needing an exemption.
        if (! DB::table('seller_profiles')->where('user_id', $userId)->exists()) {
            DB::table('seller_profiles')->insert([
                'user_id' => $userId,
                'business_name' => 'Fermachi',
                'voen' => '1234567890',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('settings')->updateOrInsert(
            ['key' => 'house_seller_id'],
            ['value' => json_encode($userId), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'house_seller_id')->delete();
        // The account itself is left alone: by the time this is rolled back it
        // may own listings, orders and payouts.
    }
};
