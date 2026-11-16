<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A member's Köməkçi Pro subscription (one per member). */
class AiSubscription extends Model
{
    public const ACTIVE = 'active';

    public const PAST_DUE = 'past_due';

    public const CANCELED = 'canceled';

    public const EXPIRED = 'expired';

    protected $fillable = [
        'user_id', 'status', 'card_uid', 'masked_pan', 'current_period_end',
        'cancel_at_period_end', 'failed_attempts', 'last_attempt_at',
    ];

    protected function casts(): array
    {
        return [
            'current_period_end' => 'datetime',
            'last_attempt_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
