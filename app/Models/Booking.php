<?php

namespace App\Models;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Booking extends Model
{
    /** @use HasFactory<\Database\Factories\BookingFactory> */
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'reference',
        'kind',
        'customer_id',
        'provider_id',
        'operator_id',
        'listing_id',
        'category_id',
        'farm_id',
        'status',
        'requested_at',
        'scheduled_for',
        'started_at',
        'completed_at',
        'cancelled_at',
        'estimated_hectares',
        'actual_hectares',
        'estimated_hours',
        'actual_hours',
        'quantity',
        'unit_price',
        'quoted_price',
        'agreed_price',
        'price_proposed_by',
        'price_agreed_at',
        'final_price',
        'currency',
        'location_lat',
        'location_lng',
        'location_address',
        'notes',
        'completion_notes',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'kind' => BookingKind::class,
            'status' => BookingStatus::class,
            'requested_at' => 'datetime',
            'scheduled_for' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'estimated_hectares' => 'decimal:2',
            'actual_hectares' => 'decimal:2',
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:2',
            'quoted_price' => 'decimal:2',
            'agreed_price' => 'decimal:2',
            'price_agreed_at' => 'datetime',
            'final_price' => 'decimal:2',
            'location_lat' => 'decimal:7',
            'location_lng' => 'decimal:7',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $booking) {
            $prefix = ($booking->kind === BookingKind::Order || $booking->kind === BookingKind::Order->value)
                ? 'OR-'
                : 'BK-';
            $booking->reference ??= $prefix.strtoupper(Str::random(10));
            $booking->requested_at ??= now();
        });
    }

    public function isOrder(): bool
    {
        return $this->kind === BookingKind::Order;
    }

    /**
     * An open request: a customer asked for a category of work/goods without
     * picking a specific listing, and no provider has claimed it yet.
     */
    public function isOpen(): bool
    {
        return $this->listing_id === null
            && $this->provider_id === null
            && $this->status === BookingStatus::Pending;
    }

    public function hasAgreedPrice(): bool
    {
        return $this->agreed_price !== null;
    }

    /**
     * Customers may cancel an accepted job only up to this moment —
     * 6 hours before the scheduled start. Null when nothing is scheduled.
     */
    public function cancellationDeadline(): ?\Illuminate\Support\Carbon
    {
        return $this->scheduled_for?->copy()->subHours(6);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class);
    }

    public function scopeForUser(Builder $q, User $user): Builder
    {
        return $q->where(function (Builder $sub) use ($user) {
            $sub->where('customer_id', $user->id)
                ->orWhere('provider_id', $user->id)
                ->orWhere('operator_id', $user->id);
        });
    }

    /** Pending open requests not yet tied to a listing or provider. */
    public function scopeOpen(Builder $q): Builder
    {
        return $q->whereNull('listing_id')
            ->whereNull('provider_id')
            ->where('status', BookingStatus::Pending->value);
    }

    /**
     * Haversine filter on the booking's job/delivery location. Rows without
     * coordinates are excluded; results are ordered nearest-first.
     */
    public function scopeWithinLocation(Builder $q, float $lat, float $lng, float $km): Builder
    {
        $expr = '6371 * acos(cos(radians(?)) * cos(radians(location_lat)) * cos(radians(location_lng) - radians(?)) + sin(radians(?)) * sin(radians(location_lat)))';

        return $q->whereNotNull('location_lat')
            ->whereNotNull('location_lng')
            ->whereRaw("$expr <= ?", [$lat, $lng, $lat, $km])
            ->selectRaw("bookings.*, $expr AS distance_km", [$lat, $lng, $lat])
            ->orderBy('distance_km');
    }
}
