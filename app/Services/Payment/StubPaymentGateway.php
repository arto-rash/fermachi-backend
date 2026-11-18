<?php

namespace App\Services\Payment;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Support\Str;

class StubPaymentGateway implements PaymentGateway
{
    public function charge(Payment $payment): Payment
    {
        // It approves without charging anyone. In production that means a free
        // Pro or an unpaid job, so a missing provider setting fails loudly.
        if (app()->isProduction()) {
            throw new \RuntimeException('StubPaymentGateway used in production: set PAYMENT_PROVIDER=united.');
        }

        // The provider's payout is the authoritative net from the booking
        // (transaction value minus the seller commission). The platform's cut is
        // whatever the buyer paid above that – i.e. the seller commission (the
        // buyer commission is 0 today, so the charge equals the base price).
        $amount = (float) $payment->amount;
        $payout = $payment->booking?->providerNet();
        if ($payout === null) {
            // No booking context: fall back to the seller-side rate only.
            $payout = round($amount * (1 - (float) config('marketplace.commission_rate', 0.20)), 2);
        }
        // Tractor jobs: the operator's share comes out of the same escrow.
        $operatorPay = $payment->booking?->isTractorJob() ? $payment->booking->operatorPay() : 0.0;
        $commission = round($amount - $payout - $operatorPay, 2);

        // Capture into escrow. The platform holds the money; it is released to
        // the provider only once both sides confirm the job is done.
        $payment->forceFill([
            'provider' => 'stub',
            'provider_reference' => 'stub_'.Str::random(16),
            'status' => PaymentStatus::Held->value,
            'commission_amount' => $commission,
            'payout_amount' => $payout,
            'operator_id' => $operatorPay > 0 ? $payment->booking->operator_id : null,
            'operator_payout_amount' => $payment->booking?->isTractorJob() ? $operatorPay : null,
        ])->save();

        return $payment;
    }

    public function confirm(Payment $payment): Payment
    {
        // Instant rail: charge() already captured into escrow, nothing to settle.
        return $payment;
    }

    public function release(Payment $payment): Payment
    {
        $payment->forceFill([
            'status' => PaymentStatus::Completed->value,
            'processed_at' => now(),
        ])->save();

        return $payment;
    }

    public function refund(Payment $payment, ?float $amount = null): Payment
    {
        $amount ??= (float) $payment->amount - (float) $payment->refunded_amount;

        $payment->forceFill([
            'status' => $this->refundedStatus($payment, $amount),
            'refunded_amount' => round((float) $payment->refunded_amount + $amount, 2),
            'refunded_at' => now(),
        ])->save();

        return $payment;
    }

    /**
     * A full refund ends the payment; a partial one (a tractor job billed on
     * fewer hectares than were paid) leaves the rest where it was.
     */
    private function refundedStatus(Payment $payment, float $amount): string
    {
        $left = (float) $payment->amount - (float) $payment->refunded_amount - $amount;

        return $left > 0.009 ? $payment->status->value : PaymentStatus::Refunded->value;
    }
}
