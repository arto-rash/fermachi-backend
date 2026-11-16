<?php

namespace App\Services\Payment;

use App\Enums\PaymentStatus;
use App\Exceptions\PaymentGatewayException;
use App\Models\Payment;
use App\Services\Payment\United\UnitedPaymentClient;
use Illuminate\Support\Facades\Log;

/**
 * Real card escrow via United Payment (Azerbaijan). Unlike the stub, funding is
 * two-phase and redirect-based: `charge()` opens a hosted checkout and returns a
 * URL the buyer is sent to (status `processing`); the money is only `held` once
 * `confirm()` re-queries United Payment and sees it approved. `confirm()` is
 * driven by the provider webhook and a client status-poll, and always re-checks
 * with United Payment rather than trusting the caller — so a forged webhook can
 * never mark a payment funded.
 */
class UnitedPaymentGateway implements PaymentGateway
{
    public function __construct(private readonly UnitedPaymentClient $client) {}

    public function charge(Payment $payment): Payment
    {
        $booking = $payment->booking;
        $payer = $payment->payer;

        $amount = (float) $payment->amount;
        // Same split as the stub: the seller's net is authoritative from the
        // booking; the platform's cut is whatever the buyer paid above it.
        $payout = $booking?->providerNet()
            ?? round($amount * (1 - (float) config('marketplace.commission_rate', 0.20)), 2);
        // Tractor jobs: the operator's share comes out of the same escrow.
        $operatorPay = $payment->booking?->isTractorJob() ? $payment->booking->operatorPay() : 0.0;
        $commission = round($amount - $payout - $operatorPay, 2);

        $ref = $payment->reference;
        $frontend = rtrim((string) config('app.frontend_url'), '/');
        $api = rtrim((string) config('app.url'), '/');
        // Where United Payment sends the buyer's browser back. Carries the payment
        // id so the return page can confirm it directly (webhook matches by ref).
        // Köməkçi Pro (`for=ai`) returns to Köməkçi, not to a booking.
        $for = ($payment->metadata['purpose'] ?? null) === 'ai_subscription' ? '&for=ai' : '';
        $ret = fn (string $outcome) => $frontend.'/pay/return?payment='.$payment->id.'&outcome='.$outcome.$for;

        $res = $this->client->checkout([
            'amount' => $amount,
            'currency' => $payment->currency ?: 'AZN',
            'clientOrderId' => $ref,
            'language' => strtoupper((string) config('united_payment.language', 'AZ')),
            'description' => $payment->metadata['description'] ?? 'Fermachi booking #'.($payment->booking_id ?? '-'),
            'partnerId' => (string) $this->client->partnerId(),
            'memberId' => (string) $payment->payer_id,
            'clientName' => $payer?->name,
            'phoneNumber' => $payer?->phone,
            'email' => $payer?->email,
            'successUrl' => $ret('paid'),
            'cancelUrl' => $ret('cancelled'),
            'declineUrl' => $ret('declined'),
            'webhookUrl' => $api.'/api/payments/united/webhook',
            // A subscription's first payment saves the card for the renewals.
            'addCard' => (bool) ($payment->metadata['add_card'] ?? false),
            'applePay' => false,
        ]);

        $payment->forceFill([
            'provider' => 'united',
            'provider_reference' => (string) ($res['transactionId'] ?? ''),
            'status' => PaymentStatus::Processing->value,
            'commission_amount' => $commission,
            'payout_amount' => $payout,
            'operator_id' => $operatorPay > 0 ? $payment->booking->operator_id : null,
            'operator_payout_amount' => $payment->booking?->isTractorJob() ? $operatorPay : null,
            'metadata' => array_merge($payment->metadata ?? [], [
                'checkout_url' => $res['url'] ?? null,
                'client_order_id' => $ref,
                'united_status' => $res['status'] ?? null,
            ]),
        ])->save();

        return $payment;
    }

    /**
     * Re-query United Payment and settle the escrow transition. Idempotent: only
     * a still-open (processing/pending) payment can move, so repeated webhook +
     * poll calls converge on the same result.
     */
    public function confirm(Payment $payment): Payment
    {
        if (! in_array($payment->status, [PaymentStatus::Processing, PaymentStatus::Pending], true)) {
            return $payment;
        }
        if (! $payment->provider_reference) {
            return $payment;
        }

        $res = $this->client->statusDetailedByTrxId($payment->provider_reference);
        $verdict = $this->classify($res);
        // Approved only when United also says the money moved.
        if ($verdict === 'approved' && ($res['isSuccess'] ?? null) !== true) {
            $verdict = 'pending';
        }

        if ($verdict === 'approved') {
            $payment->forceFill([
                'status' => PaymentStatus::Held->value,
                'metadata' => array_merge($payment->metadata ?? [], ['confirm_response' => $res]),
            ])->save();
        } elseif ($verdict === 'declined') {
            $payment->forceFill([
                'status' => PaymentStatus::Failed->value,
                'metadata' => array_merge($payment->metadata ?? [], ['confirm_response' => $res]),
            ])->save();
        }
        // pending → leave as-is; a later webhook/poll will settle it.

        return $payment;
    }

    public function release(Payment $payment): Payment
    {
        // Book-only: the money sits in the platform's United Payment account.
        // Paying the seller out (Transfer to their card/IBAN) is a separate step.
        $payment->forceFill([
            'status' => PaymentStatus::Completed->value,
            'processed_at' => now(),
        ])->save();

        return $payment;
    }

    public function refund(Payment $payment, ?float $amount = null): Payment
    {
        $amount ??= (float) $payment->amount - (float) $payment->refunded_amount;

        $res = $this->client->refund($payment->provider_reference, $amount);
        if ($this->classify($res) !== 'approved') {
            throw new PaymentGatewayException('United Payment refund was not approved: '.json_encode($res));
        }

        $payment->forceFill([
            'status' => $this->refundedStatus($payment, $amount),
            'refunded_amount' => round((float) $payment->refunded_amount + $amount, 2),
            'refunded_at' => now(),
            'metadata' => array_merge($payment->metadata ?? [], ['refund_response' => $res]),
        ])->save();

        return $payment;
    }

    /**
     * Classify a United Payment status/refund response into approved | declined |
     * pending. The API uses a few different vocabularies across endpoints
     * ("APPROVED", "Pending", "DECLINED"…); unknown values are treated as
     * still-pending and logged, so a genuine payment is never wrongly failed.
     * "00" is NOT an approval: the plain status call returns it for a pending
     * order too.
     */
    private function classify(array $res): string
    {
        $s = strtolower(trim((string) ($res['status'] ?? $res['statusCode'] ?? $res['transactionStatus'] ?? '')));

        if (in_array($s, ['approved', 'completed', 'success', 'successful', 'paid'], true)) {
            return 'approved';
        }
        if (in_array($s, ['declined', 'failed', 'error', 'cancelled', 'canceled', 'expired', 'reversed'], true)) {
            return 'declined';
        }

        Log::info('United Payment: unclassified status', ['status' => $s, 'response' => $res]);

        return 'pending';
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
