<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payment\United\UnitedPaymentClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Apple Pay / Google Pay (token payments) via United Payment — the non-decrypted
 * flows. Backend endpoints only: the client obtains a payment token from Apple/
 * Google and passes it to `complete`. The client-side Pay buttons (Apple Pay JS /
 * Google Pay API, which need a merchant cert + domain verification) are not built
 * yet, so these are exercised via the API for now.
 */
class UnitedTokenPaymentController extends Controller
{
    public function __construct(private readonly UnitedPaymentClient $client) {}

    /** Create an order; returns the orderId to complete the payment against. */
    public function createOrder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'method' => ['required', 'in:apple,google'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency' => ['nullable', 'string', 'size:3'],
            'description' => ['nullable', 'string', 'max:255'],
            'client_order_id' => ['nullable', 'string', 'max:120'],
        ]);

        $res = $this->client->tokenOrderCreate([
            'transactionType' => $data['method'] === 'apple' ? 'ApplePayToken' : 'GooglePayToken',
            'amount' => (float) $data['amount'],
            'currency' => $data['currency'] ?? 'AZN',
            'clientOrderId' => $data['client_order_id'] ?? ('AGP-'.Str::upper(Str::random(12))),
            'description' => $data['description'] ?? 'Fermachi payment',
            'partnerId' => (string) $this->client->partnerId(),
            'memberId' => (string) $request->user()->id,
        ]);

        return response()->json($res);
    }

    /** Apple Pay merchant-session validation, for the Apple Pay JS handshake. */
    public function applePayValidation(Request $request, string $orderId): JsonResponse
    {
        return response()->json($this->client->applePayValidation($orderId));
    }

    public function applePayComplete(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate(['paymentTokenData' => ['required', 'array']]);

        return response()->json($this->client->applePayComplete($orderId, [
            'paymentTokenData' => $data['paymentTokenData'],
            'partnerId' => (string) $this->client->partnerId(),
            'memberId' => (string) $request->user()->id,
        ]));
    }

    public function googlePayComplete(Request $request, string $orderId): JsonResponse
    {
        $data = $request->validate(['paymentTokenData' => ['required', 'array']]);

        return response()->json($this->client->googlePayComplete($orderId, [
            'paymentTokenData' => $data['paymentTokenData'],
            'partnerId' => (string) $this->client->partnerId(),
            'memberId' => (string) $request->user()->id,
        ]));
    }
}
