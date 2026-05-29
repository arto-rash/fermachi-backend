<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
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
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+99450'.fake()->unique()->numerify('#######'),
            'email_verified_at' => now(),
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
}
