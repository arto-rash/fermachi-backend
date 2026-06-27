<?php

namespace App\Services\Payment;

use App\Models\Payment;

interface PaymentGateway
{
    /**
     * Begin processing a payment. Returns a (possibly updated) payment record.
     * Implementations should set provider_reference and either:
     *   - completed status (for cash / instant rails), or
     *   - processing status (for async rails that will fulfill via webhook).
     */
    public function charge(Payment $payment): Payment;

    /**
     * Release escrowed funds to the payee (held → completed). Called when both
     * sides have confirmed the job is done.
     */
    public function release(Payment $payment): Payment;

    /**
     * Issue a (full or partial) refund (works on held or completed payments).
     */
    public function refund(Payment $payment, ?float $amount = null): Payment;
}
