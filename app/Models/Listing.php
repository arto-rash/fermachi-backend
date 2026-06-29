<?php

namespace App\Models;

use App\Enums\ApprovalStatus;
use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\PriceUnit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Listing extends Model
{
    /** @use HasFactory<\Database\Factories\ListingFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'provider_id',
        'category_id',
        'type',
        'title',
        'description',
        'status',
        'price',
        'price_unit',
        'currency',
        'current_lat',
        'current_lng',
        'service_radius_km',
        'quantity_available',
        'unit',
        'photo_url',
        'photos',
        'attributes',
        'approval_status',
        'approved_at',
        'approved_by',
        'rejection_reason',
        'premium_until',
    ];

    protected function casts(): array
    {
        return [
            'type' => ListingType::class,
            'status' => ListingStatus::class,
            'price_unit' => PriceUnit::class,
            'approval_status' => ApprovalStatus::class,
            'approved_at' => 'datetime',
            'premium_until' => 'datetime',
            'photos' => 'array',
            'attributes' => 'array',
            'price' => 'decimal:2',
            'quantity_available' => 'decimal:2',
            'current_lat' => 'decimal:7',
            'current_lng' => 'decimal:7',
            'service_radius_km' => 'decimal:2',
            'rating_avg' => 'decimal:2',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** A paid promotion that hasn't lapsed yet. */
    public function isPremium(): bool
    {
        return $this->premium_until !== null && $this->premium_until->isFuture();
    }

    public function scopeAvailable(Builder $q): Builder
    {
        return $q->where('status', ListingStatus::Available->value);
    }

    /** Publicly visible: approved by an admin. */
    public function scopeApproved(Builder $q): Builder
    {
        return $q->where('approval_status', ApprovalStatus::Approved->value);
    }

    public function scopeOfType(Builder $q, ListingType|string $type): Builder
    {
        return $q->where('type', $type instanceof ListingType ? $type->value : $type);
    }

    public function scopeOfCategory(Builder $q, int $categoryId): Builder
    {
        return $q->where('category_id', $categoryId);
    }

    /**
     * Approximate distance filter (haversine) – Postgres-friendly raw SQL.
     * Listings without coordinates (e.g. goods) are naturally excluded.
     */
    public function scopeWithinRadius(Builder $q, float $lat, float $lng, float $km): Builder
    {
        $expr = '6371 * acos(cos(radians(?)) * cos(radians(current_lat)) * cos(radians(current_lng) - radians(?)) + sin(radians(?)) * sin(radians(current_lat)))';

        return $q->whereNotNull('current_lat')
            ->whereNotNull('current_lng')
            ->whereRaw("$expr <= ?", [$lat, $lng, $lat, $km])
            ->selectRaw("listings.*, $expr AS distance_km", [$lat, $lng, $lat])
            ->orderBy('distance_km');
    }
}
