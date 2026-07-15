<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time code sent to a phone number, and the proof it was answered.
 *
 * Not tied to a user: registration proves the number before the account exists.
 */
class PhoneVerification extends Model
{
    public const PURPOSE_REGISTER = 'register';

    public const PURPOSE_PASSWORD_RESET = 'password_reset';

    protected $fillable = [
        'phone', 'purpose', 'code_hash', 'attempts', 'expires_at',
        'verified_at', 'token', 'token_expires_at', 'consumed_at', 'ip',
    ];

    protected $hidden = ['code_hash', 'token'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'token_expires_at' => 'datetime',
            'consumed_at' => 'datetime',
        ];
    }

    /** Codes that are still answerable: unused and in date. */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNull('consumed_at')->where('expires_at', '>', now());
    }

    public function scopeFor(Builder $query, string $phone, string $purpose): Builder
    {
        return $query->where('phone', $phone)->where('purpose', $purpose);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /** A verified row whose hand-back token is still good. */
    public function hasLiveToken(): bool
    {
        return $this->verified_at !== null
            && $this->consumed_at === null
            && $this->token_expires_at !== null
            && $this->token_expires_at->isFuture();
    }
}
