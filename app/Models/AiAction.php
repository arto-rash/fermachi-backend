<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something Köməkçi prepared for the user (an order, a cancellation). It runs
 * only when the user confirms it, once, through the same action the screens
 * use, so every server rule still applies.
 */
class AiAction extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    /** A draft older than this is stale (prices, dates and jobs move). */
    public const TTL_HOURS = 24;

    protected $fillable = ['user_id', 'ai_message_id', 'type', 'payload', 'status', 'result', 'expires_at'];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'result' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->status === self::PENDING && $this->expires_at->isPast();
    }

    /** The state a card shows. */
    public function displayStatus(): string
    {
        return $this->isExpired() ? self::EXPIRED : $this->status;
    }
}
