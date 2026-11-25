<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /** Tractor jobs paid off the card rail (OfflinePaymentGateway). */
    public const PROVIDER_CASH = 'cash';

    public const PROVIDER_BANK = 'bank';

    protected $fillable = [
        'booking_id',
        'payer_id',
        'payee_id',
        'operator_id',
        'reference',
        'amount',
        'commission_amount',
        'payout_amount',
        'operator_payout_amount',
        'currency',
        'method',
        'provider',
        'provider_reference',
        'status',
        'processed_at',
        'refunded_at',
        'refunded_amount',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'commission_owed' => 'boolean',
            'payout_amount' => 'decimal:2',
            'operator_payout_amount' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'method' => PaymentMethod::class,
            'status' => PaymentStatus::class,
            'processed_at' => 'datetime',
            'refunded_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $payment) {
            $payment->reference ??= 'PMT-'.strtoupper(Str::random(12));
        });
    }

    /** Not paid or received by a test account (admin counts and exports). */
    public function scopeReal(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        return $q->where(fn ($w) => $w->whereNull($q->qualifyColumn('payer_id'))->orWhereNotIn($q->qualifyColumn('payer_id'), User::testIds()))
            ->where(fn ($w) => $w->whereNull($q->qualifyColumn('payee_id'))->orWhereNotIn($q->qualifyColumn('payee_id'), User::testIds()));
    }

    public function isOffline(): bool
    {
        return in_array($this->provider, [self::PROVIDER_CASH, self::PROVIDER_BANK], true);
    }

    /** A bank transfer the farmer says they sent, not yet seen on our account. */
    public function isPendingBankTransfer(): bool
    {
        return $this->provider === self::PROVIDER_BANK && $this->status === PaymentStatus::Pending;
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_id')->withTrashed();
    }

    public function payee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payee_id')->withTrashed();
    }
}
