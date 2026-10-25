<?php

namespace App\Services\Payment;

use App\Models\Payment;

/**
 * Sends cash and bank-transfer payments to the offline bookkeeping and every
 * other payment to the card rail, so a refund or release anywhere in the app
 * never asks a card provider about money it never saw.
 */
class RoutingPaymentGateway implements PaymentGateway
{
    public function __construct(private readonly PaymentGateway $online, private readonly OfflinePaymentGateway $offline) {}

    private function for(Payment $payment): PaymentGateway
    {
        return $payment->isOffline() ? $this->offline : $this->online;
    }

    public function charge(Payment $payment): Payment
    {
        return $this->for($payment)->charge($payment);
    }

    public function confirm(Payment $payment): Payment
    {
        return $this->for($payment)->confirm($payment);
    }

    public function release(Payment $payment): Payment
    {
        return $this->for($payment)->release($payment);
    }

    public function refund(Payment $payment, ?float $amount = null): Payment
    {
        return $this->for($payment)->refund($payment, $amount);
    }
}
