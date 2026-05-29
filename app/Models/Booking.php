<?php

namespace App\Models;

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
        'farmer_id',
        'farm_id',
        'service_id',
        'tractor_id',
        'owner_id',
        'operator_id',
        'implement_id',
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
        'quoted_price',
        'final_price',
        'currency',
        'pickup_lat',
        'pickup_lng',
        'notes',
        'completion_notes',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => BookingStatus::class,
            'requested_at' => 'datetime',
            'scheduled_for' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'estimated_hectares' => 'decimal:2',
            'actual_hectares' => 'decimal:2',
            'quoted_price' => 'decimal:2',
            'final_price' => 'decimal:2',
            'pickup_lat' => 'decimal:7',
            'pickup_lng' => 'decimal:7',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $booking) {
            $booking->reference ??= 'BK-'.strtoupper(Str::random(10));
            $booking->requested_at ??= now();
        });
    }

    public function farmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'farmer_id');
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id');
    }

    public function farm(): BelongsTo
    {
        return $this->belongsTo(Farm::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function tractor(): BelongsTo
    {
        return $this->belongsTo(Tractor::class);
    }

    public function implementUsed(): BelongsTo
    {
        return $this->belongsTo(Implement::class, 'implement_id');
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
            $sub->where('farmer_id', $user->id)
                ->orWhere('owner_id', $user->id)
                ->orWhere('operator_id', $user->id);
        });
    }
}
