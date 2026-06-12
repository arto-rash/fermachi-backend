<?php

namespace App\Services\Payment;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Support\Str;

class StubPaymentGateway implements PaymentGateway
{
    public function charge(Payment $payment): Payment
    {
        // Platform commission is taken from every charge; the rest is the
        // provider's payout.
        $rate = (float) config('marketplace.commission_rate', 0.05);
        $commission = round((float) $payment->amount * $rate, 2);

        $payment->forceFill([
            'provider' => 'stub',
            'provider_reference' => 'stub_'.Str::random(16),
            'status' => PaymentStatus::Completed->value,
            'processed_at' => now(),
            'commission_amount' => $commission,
            'payout_amount' => round((float) $payment->amount - $commission, 2),
        ])->save();

        return $payment;
    }

    public function refund(Payment $payment, ?float $amount = null): Payment
    {
        $amount ??= (float) $payment->amount;

        $payment->forceFill([
            'status' => PaymentStatus::Refunded->value,
            'refunded_amount' => $amount,
            'refunded_at' => now(),
        ])->save();

        return $payment;
    }
}
