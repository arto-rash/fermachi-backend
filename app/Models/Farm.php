<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Farm extends Model
{
    /** @use HasFactory<\Database\Factories\FarmFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'name',
        'address',
        'region',
        'country',
        'latitude',
        'longitude',
        'size_hectares',
        'boundary',
        'primary_crop',
        'soil_type',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'size_hectares' => 'decimal:2',
            'boundary' => 'array',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /** Production sectors this farm operates in (crops, livestock, dairy ...). */
    public function sectors(): BelongsToMany
    {
        return $this->belongsToMany(Sector::class, 'farm_sector');
    }
}
