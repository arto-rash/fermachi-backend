<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An owner's invitation to an operator to drive a won job at a pay per
 * hectare. It lapses after `marketplace.tractor.invite_ttl_hours`; a decline
 * or a lapse puts the job back to needs_operator.
 */
class OperatorInvite extends Model
{
    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const EXPIRED = 'expired';

    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'booking_id', 'owner_id', 'operator_id', 'rate_per_ha', 'status', 'expires_at', 'responded_at',
    ];

    protected function casts(): array
    {
        return [
            'rate_per_ha' => 'decimal:2',
            'expires_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id')->withTrashed();
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'operator_id')->withTrashed();
    }

    /** Pending and not yet lapsed (the sweeper marks lapsed ones expired). */
    public function scopeLive(Builder $q): Builder
    {
        return $q->where('status', self::PENDING)->where('expires_at', '>', now());
    }

    public function isLive(): bool
    {
        return $this->status === self::PENDING && $this->expires_at->isFuture();
    }

    /** What the operator earns on the job's hectares. */
    public function total(): float
    {
        return round((float) $this->booking->estimated_hectares * (float) $this->rate_per_ha, 2);
    }
}
