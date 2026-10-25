<?php

namespace App\Services\Payment;

use App\Enums\PaymentStatus;
use App\Models\Payment;

/**
 * Tractor-job payments that never touch a card rail (FLOWS.md "Traktor işi"
 * → Money): `cash` (the farmer pays the owner after the work, and our
 * commission is a debt the owner owes us: `commission_owed`) and `bank` (the
 * farmer transfers to our account; an admin marks it received). Every step
 * is bookkeeping only: "holding" records the split, "releasing" closes it,
 * "refunding" lowers what is due. Nothing is sent anywhere.
 */
class OfflinePaymentGateway implements PaymentGateway
{
    /** Funded: split the amount like an escrow capture (pending bank → held). */
    public function charge(Payment $payment): Payment
    {
        $booking = $payment->booking;
        $amount = (float) $payment->amount;
        $payout = $booking?->providerNet() ?? round($amount * (1 - (float) config('marketplace.tractor.commission_rate', 0.10)), 2);
        $operatorPay = $booking?->isTractorJob() ? $booking->operatorPay() : 0.0;

        $payment->forceFill([
            'status' => PaymentStatus::Held->value,
            'commission_amount' => round($amount - $payout - $operatorPay, 2),
            'payout_amount' => $payout,
            'operator_id' => $operatorPay > 0 ? $booking->operator_id : null,
            'operator_payout_amount' => $booking?->isTractorJob() ? $operatorPay : null,
            'processed_at' => $payment->provider === Payment::PROVIDER_BANK ? now() : $payment->processed_at,
        ])->save();

        return $payment;
    }

    public function confirm(Payment $payment): Payment
    {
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
        $left = (float) $payment->amount - (float) $payment->refunded_amount - $amount;

        $payment->forceFill([
            'status' => $left > 0.009 ? $payment->status->value : PaymentStatus::Refunded->value,
            'refunded_amount' => round((float) $payment->refunded_amount + $amount, 2),
            'refunded_at' => now(),
        ])->save();

        return $payment;
    }
}
