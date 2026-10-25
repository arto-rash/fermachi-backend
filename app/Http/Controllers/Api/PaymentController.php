<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\PaymentGatewayException;
use App\Http\Controllers\Controller;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Booking;
use App\Models\Payment;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\PaymentSettler;
use App\Services\TractorJobLifecycle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Payments
 */
class PaymentController extends Controller
{
    public function __construct(protected PaymentGateway $gateway) {}

    public function storeForBooking(StorePaymentRequest $request, Booking $booking, TractorJobLifecycle $lifecycle): JsonResponse
    {
        $this->authorize('pay', $booking);

        // Tractor jobs (FLOWS.md "Traktor işi" → Money): cash or a bank
        // transfer to us; a card ("Tezliklə") only when switched on.
        $method = $request->input('method');
        $offline = null;
        if ($booking->isTractorJob()) {
            $card = $method === PaymentMethod::Card->value && config('marketplace.tractor.card_payments');
            $offline = match ($method) {
                PaymentMethod::Cash->value => Payment::PROVIDER_CASH,
                PaymentMethod::BankTransfer->value => Payment::PROVIDER_BANK,
                default => null,
            };
            abort_if(! $card && $offline === null, 422, __('messages.card_soon'));
            abort_if($booking->payments()->where('provider', Payment::PROVIDER_BANK)->where('status', PaymentStatus::Pending->value)->exists(), 422, __('messages.bank_transfer_pending'));
        }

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
            'method' => $method,
            'provider' => $offline ?? config('app.payment_provider', env('PAYMENT_PROVIDER', 'stub')),
            'provider_reference' => $request->input('provider_reference'),
            'status' => PaymentStatus::Pending->value,
            'metadata' => $booking->isTractorJob() ? ['purpose' => $booking->status === BookingStatus::Cancelled ? 'cancellation_fee' : 'booking_payment'] : null,
        ]);

        // A bank transfer waits for an admin to see it on our account
        // (PATCH admin/payments/{id}/received); until then the job shows
        // `awaiting_bank`.
        if ($offline === Payment::PROVIDER_BANK) {
            return PaymentResource::make($payment)->response()->setStatusCode(201);
        }
        // Cash: no prepay. The job is ready now, the farmer pays the owner
        // after the work, and the owner owes us the commission.
        if ($offline === Payment::PROVIDER_CASH) {
            $payment->forceFill(['commission_owed' => true]);
        }

        try {
            $payment = $this->gateway->charge($payment);
        } catch (PaymentGatewayException $e) {
            report($e);
            // Don't leave an orphaned pending row when the provider never took it.
            $payment->delete();
            abort(503, __('messages.payment_unavailable'));
        }

        // A normal booking payment is HELD in escrow until both sides confirm the
        // job is done. A late-cancellation fee, by contrast, settles immediately —
        // but only once actually funded: redirect rails (United Payment) are still
        // `processing` here and settle on confirm() instead.
        if ($booking->status === BookingStatus::Cancelled && $payment->status === PaymentStatus::Held) {
            $payment = $this->gateway->release($payment);
        }
        // A funded tractor job is ready to work (redirect rails: on confirm()).
        if ($payment->status === PaymentStatus::Held) {
            $lifecycle->funded($booking);
        }

        return PaymentResource::make($payment)->response()->setStatusCode(201);
    }

    /**
     * Settle a redirect payment after the buyer returns from the hosted page.
     * The client polls this; the provider webhook calls the same path. Safe to
     * call repeatedly — the gateway re-checks the provider and only an open
     * payment can move.
     */
    public function confirm(Request $request, Payment $payment, PaymentSettler $settle): PaymentResource
    {
        abort_unless(
            $request->user()->id === $payment->payer_id || $request->user()->isAdmin(),
            403,
        );

        return PaymentResource::make($settle($payment->loadMissing('booking')));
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
