<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An owner's offer on a tractor job: a tractor, a price per hectare and exact
 * days inside the farmer's window. The farmer accepts one; the rest decline.
 */
class JobOffer extends Model
{
    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const WITHDRAWN = 'withdrawn';

    public const EXPIRED = 'expired';

    protected $fillable = [
        'booking_id', 'provider_id', 'equipment_id', 'price_per_ha', 'start_date', 'end_date',
        'self_operated', 'note', 'status', 'responded_at',
    ];

    protected function casts(): array
    {
        return [
            'price_per_ha' => 'decimal:2',
            'start_date' => 'date',
            'end_date' => 'date',
            'self_operated' => 'boolean',
            'responded_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'provider_id')->withTrashed();
    }

    public function equipment(): BelongsTo
    {
        return $this->belongsTo(Equipment::class);
    }

    public function scopePending(Builder $q): Builder
    {
        return $q->where('status', self::PENDING);
    }

    /** The farmer's hectares × this price. */
    public function totalFor(Booking $job): float
    {
        return round((float) $job->estimated_hectares * (float) $this->price_per_ha, 2);
    }

    /** Outside the farmer's price range (flagged, never blocked). */
    public function outsideRange(Booking $job): bool
    {
        $p = (float) $this->price_per_ha;

        return ($job->price_min_per_ha !== null && $p < (float) $job->price_min_per_ha)
            || ($job->price_max_per_ha !== null && $p > (float) $job->price_max_per_ha);
    }
}
