<?php

namespace App\Services\Payment;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Services\Ai\AiPlan;
use App\Services\TractorJobLifecycle;

/**
 * Re-checks a redirect payment with the provider and applies the escrow rule:
 * a normal booking payment funds escrow (`held`), while a late-cancellation fee
 * (owed immediately, not escrowed) settles straight to `completed`. Shared by
 * the client status-poll (PaymentController@confirm) and the provider webhook,
 * so both go through exactly one, idempotent path.
 */
class PaymentSettler
{
    public function __construct(private readonly PaymentGateway $gateway, private readonly TractorJobLifecycle $tractor) {}

    public function __invoke(Payment $payment): Payment
    {
        $payment = $this->gateway->confirm($payment);

        // Köməkçi Pro: no booking, no escrow; a paid one turns Pro on.
        if (($payment->metadata['purpose'] ?? null) === 'ai_subscription') {
            if ($payment->status === PaymentStatus::Held) {
                app(AiPlan::class)->activate($payment);
            }

            return $payment->fresh();
        }

        if ($payment->status === PaymentStatus::Held && $payment->booking?->status === BookingStatus::Cancelled) {
            $payment = $this->gateway->release($payment);
        }
        if ($payment->status === PaymentStatus::Held && $payment->booking) {
            $this->tractor->funded($payment->booking);
        }

        return $payment;
    }
}
