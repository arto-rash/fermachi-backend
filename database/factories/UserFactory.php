<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected static ?string $password;

    /**
     * Rayons / major cities of Azerbaijan used as fallback regions.
     */
    public const AZ_REGIONS = [
        'Bakı', 'Gəncə', 'Sumqayıt', 'Mingəçevir', 'Lənkəran',
        'Şəki', 'Quba', 'Xaçmaz', 'Şirvan', 'Salyan',
        'İmişli', 'Göyçay', 'Tovuz', 'İsmayıllı', 'Qazax',
        'Ağdaş', 'Bərdə', 'Yevlax', 'Naftalan', 'Beyləqan',
        'Zaqatala', 'Qax', 'Quba', 'Astara', 'Cəlilabad',
    ];

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            // Optional since the phone-first switch; kept on the default state
            // because plenty of fixtures still assert against a member's email.
            'email' => fake()->unique()->safeEmail(),
            // 50 is an Azercell prefix, so factory numbers are real AZ mobiles
            // and pass AzerbaijaniMobile / SmsGateway unchanged.
            'phone' => '+99450'.fake()->unique()->numerify('#######'),
            'email_verified_at' => now(),
            'phone_verified_at' => now(),
            // Identity proven with SIMA, as a fully onboarded member would be.
            // Use simaUnverified() to exercise the auction's identity gate.
            'sima_verified_at' => now(),
            'sima_ref' => 'sima_'.Str::random(16),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'locale' => 'az',
            'country' => 'AZ',
            'region' => fake()->randomElement(self::AZ_REGIONS),
            'home_lat' => fake()->latitude(38.4, 41.9),
            'home_lng' => fake()->longitude(44.8, 50.4),
            'is_active' => true,
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['email_verified_at' => null]);
    }

    /** A member who has not proven their phone – i.e. a pre-OTP legacy row. */
    public function phoneUnverified(): static
    {
        return $this->state(fn () => ['phone_verified_at' => null]);
    }

    /** A member who has not proven their identity with SIMA, so cannot bid. */
    public function simaUnverified(): static
    {
        return $this->state(fn () => ['sima_verified_at' => null, 'sima_ref' => null, 'sima_name' => null]);
    }

    /** A legacy row from before phones were collected: email only, no number. */
    public function withoutPhone(): static
    {
        return $this->state(fn () => ['phone' => null, 'phone_verified_at' => null]);
    }
}
