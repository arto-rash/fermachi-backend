<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Payment\PaymentSettler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * United Payment posts here after the buyer finishes on the hosted checkout page.
 * The payload is untrusted: we find our payment by clientOrderId/transactionId
 * and re-query the provider (PaymentSettler), so a forged webhook can never fund
 * an order — the authoritative status always comes from United Payment.
 */
class UnitedPaymentWebhookController extends Controller
{
    public function __invoke(Request $request, PaymentSettler $settle): JsonResponse
    {
        $clientOrderId = $request->input('clientOrderId') ?? $request->input('orderId');
        $transactionId = $request->input('transactionId');

        if (! $clientOrderId && ! $transactionId) {
            Log::warning('United Payment webhook: no identifier in payload', $request->all());

            return response()->json(['received' => true]);
        }

        $payment = Payment::query()
            ->where(function ($q) use ($clientOrderId, $transactionId) {
                if ($clientOrderId) {
                    $q->orWhere('reference', $clientOrderId);
                }
                if ($transactionId) {
                    $q->orWhere('provider_reference', (string) $transactionId);
                }
            })
            ->latest('id')
            ->first();

        if ($payment) {
            $settle($payment->loadMissing('booking'));
        } else {
            Log::warning('United Payment webhook: no matching payment', $request->all());
        }

        // Always 200: our lookup miss is not the provider's problem to retry.
        return response()->json(['received' => true]);
    }
}
