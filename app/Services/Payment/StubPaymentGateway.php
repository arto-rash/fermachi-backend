<?php

namespace App\Services\Payment;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Support\Str;

class StubPaymentGateway implements PaymentGateway
{
    public function charge(Payment $payment): Payment
    {
        $payment->forceFill([
            'provider' => 'stub',
            'provider_reference' => 'stub_'.Str::random(16),
            'status' => PaymentStatus::Completed->value,
            'processed_at' => now(),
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
