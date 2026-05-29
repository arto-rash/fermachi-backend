<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Service extends Model
{
    /** @use HasFactory<\Database\Factories\ServiceFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'billing_unit',
        'suggested_rate',
        'icon',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'suggested_rate' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    public function tractors(): BelongsToMany
    {
        return $this->belongsToMany(Tractor::class, 'service_tractor')
            ->withPivot('rate')
            ->withTimestamps();
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }
}
