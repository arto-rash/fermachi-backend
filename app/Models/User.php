<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'avatar_url',
        'locale',
        'country',
        'region',
        'home_lat',
        'home_lng',
        'is_active',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'home_lat' => 'decimal:7',
            'home_lng' => 'decimal:7',
            'is_active' => 'boolean',
            'suspended_at' => 'datetime',
            'rating_avg' => 'decimal:2',
        ];
    }

    public function farms(): HasMany
    {
        return $this->hasMany(Farm::class);
    }

    public function ownedTractors(): HasMany
    {
        return $this->hasMany(Tractor::class, 'owner_id');
    }

    public function operatedTractors(): HasMany
    {
        return $this->hasMany(Tractor::class, 'operator_id');
    }

    public function bookingsAsFarmer(): HasMany
    {
        return $this->hasMany(Booking::class, 'farmer_id');
    }

    public function bookingsAsOwner(): HasMany
    {
        return $this->hasMany(Booking::class, 'owner_id');
    }

    public function bookingsAsOperator(): HasMany
    {
        return $this->hasMany(Booking::class, 'operator_id');
    }

    public function reviewsReceived(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewee_id');
    }

    public function reviewsGiven(): HasMany
    {
        return $this->hasMany(Review::class, 'reviewer_id');
    }

    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    public function isFarmer(): bool
    {
        return $this->hasRole(UserRole::Farmer->value);
    }

    public function isOwner(): bool
    {
        return $this->hasRole(UserRole::Owner->value);
    }

    public function isOperator(): bool
    {
        return $this->hasRole(UserRole::Operator->value);
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(UserRole::Admin->value);
    }
}
