<?php

namespace App\Services\Payment;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Support\Str;

class StubPaymentGateway implements PaymentGateway
{
    public function charge(Payment $payment): Payment
    {
        // The provider's payout is the authoritative net from the booking
        // (transaction value minus the seller commission). The platform's cut is
        // whatever the buyer paid above that – i.e. the seller commission plus
        // the buyer commission already baked into the charged amount.
        $amount = (float) $payment->amount;
        $payout = $payment->booking?->providerNet();
        if ($payout === null) {
            // No booking context: fall back to the seller-side rate only.
            $payout = round($amount * (1 - (float) config('marketplace.commission_rate', 0.05)), 2);
        }
        $commission = round($amount - $payout, 2);

        $payment->forceFill([
            'provider' => 'stub',
            'provider_reference' => 'stub_'.Str::random(16),
            'status' => PaymentStatus::Completed->value,
            'processed_at' => now(),
            'commission_amount' => $commission,
            'payout_amount' => $payout,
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
