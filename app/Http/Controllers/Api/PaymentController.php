<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Booking;
use App\Models\Payment;
use App\Services\Payment\PaymentGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Payments
 */
class PaymentController extends Controller
{
    public function __construct(protected PaymentGateway $gateway) {}

    public function storeForBooking(StorePaymentRequest $request, Booking $booking): JsonResponse
    {
        $this->authorize('pay', $booking);

        // The amount is not negotiable at payment time: it must equal what is
        // owed (agreed price + delivery fee, or the late-cancellation fee).
        // Never trust the client-side number.
        $due = $booking->totalDue();
        if ($due !== null && abs((float) $request->input('amount') - $due) > 0.01) {
            abort(422, 'Payment amount must match the amount due: '.$due.' '.($booking->currency ?? 'AZN').'.');
        }

        $payment = Payment::create([
            'booking_id' => $booking->id,
            'payer_id' => $request->user()->id,
            'payee_id' => $booking->provider_id,
            'amount' => $request->input('amount'),
            'currency' => $request->input('currency', $booking->currency ?? 'AZN'),
            'method' => $request->input('method'),
            'provider' => config('app.payment_provider', env('PAYMENT_PROVIDER', 'stub')),
            'provider_reference' => $request->input('provider_reference'),
        ]);

        $payment = $this->gateway->charge($payment);

        // A normal booking payment is HELD in escrow until both sides confirm the
        // job is done. A late-cancellation fee, by contrast, settles immediately.
        if ($booking->status === BookingStatus::Cancelled) {
            $payment = $this->gateway->release($payment);
        }

        return PaymentResource::make($payment)->response()->setStatusCode(201);
    }

    public function show(Request $request, Payment $payment): PaymentResource
    {
        abort_unless(
            $request->user()->id === $payment->payer_id
                || $request->user()->id === $payment->payee_id
                || $request->user()->isAdmin(),
            403
        );

        return PaymentResource::make($payment);
    }

    public function refund(Request $request, Payment $payment): PaymentResource
    {
        abort_unless($request->user()->isAdmin(), 403);

        $amount = $request->input('amount') !== null ? (float) $request->input('amount') : null;
        $payment = $this->gateway->refund($payment, $amount);

        return PaymentResource::make($payment);
    }
}
