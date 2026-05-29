<?php

namespace App\Models;

use App\Enums\TractorStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Tractor extends Model
{
    /** @use HasFactory<\Database\Factories\TractorFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'owner_id',
        'operator_id',
        'name',
        'make',
        'model',
        'year',
        'horsepower',
        'registration_number',
        'status',
        'hourly_rate',
        'daily_rate',
        'per_hectare_rate',
        'current_lat',
        'current_lng',
        'service_radius_km',
        'photo_url',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'status' => TractorStatus::class,
            'hourly_rate' => 'decimal:2',
            'daily_rate' => 'decimal:2',
            'per_hectare_rate' => 'decimal:2',
            'current_lat' => 'decimal:7',
            'current_lng' => 'decimal:7',
            'service_radius_km' => 'decimal:2',
            'rating_avg' => 'decimal:2',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function implements(): BelongsToMany
    {
        return $this->belongsToMany(Implement::class, 'implement_tractor')
            ->withPivot(['is_owned', 'notes'])
            ->withTimestamps();
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'service_tractor')
            ->withPivot('rate')
            ->withTimestamps();
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function scopeAvailable(Builder $q): Builder
    {
        return $q->where('status', TractorStatus::Available->value);
    }

    /**
     * Approximate distance filter (haversine) — Postgres-friendly raw SQL.
     */
    public function scopeWithinRadius(Builder $q, float $lat, float $lng, float $km): Builder
    {
        $expr = '6371 * acos(cos(radians(?)) * cos(radians(current_lat)) * cos(radians(current_lng) - radians(?)) + sin(radians(?)) * sin(radians(current_lat)))';

        return $q->whereNotNull('current_lat')
            ->whereNotNull('current_lng')
            ->whereRaw("$expr <= ?", [$lat, $lng, $lat, $km])
            ->selectRaw("tractors.*, $expr AS distance_km", [$lat, $lng, $lat])
            ->orderBy('distance_km');
    }
}
