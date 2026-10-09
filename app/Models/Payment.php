<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class Payment extends Model
{
    /** @use HasFactory<\Database\Factories\PaymentFactory> */
    use HasFactory;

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
