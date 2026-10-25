<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Booking;
use App\Models\JobOffer;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\TractorJobNotification;
use App\Services\Payment\PaymentGateway;
use App\Services\TractorJobLifecycle;
use App\Support\AdminAudit;
use App\Support\BookingConversation;
use App\Support\TractorMatching;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;

/**
 * @group Admin
 *
 * An admin steering a tractor job by hand (FLOWS.md "Traktor işi" → Admin):
 * moving it to any stage with a note, and confirming a bank transfer reached
 * our account. Both are logged; the farmer and whoever works it are told.
 */
class AdminBookingController extends Controller
{
    /** The stages an admin can move a job to. */
    public const TARGETS = ['open', 'ready', 'in_progress', 'completed', 'cancelled'];

    public function __construct(private readonly PaymentGateway $gateway, private readonly TractorJobLifecycle $life) {}

    /**
     * Move a tractor job: open (back in the nearby feed, the taker removed,
     * money returned), ready (scheduled; a declared bank transfer counts as
     * received), in_progress, completed (settled as if the farmer
     * confirmed), cancelled (held money returned in full). Ready, in progress
     * and completed need someone who took it.
     */
    public function status(Request $request, Booking $booking): JsonResponse
    {
        abort_unless($booking->isTractorJob(), 422, __('messages.admin_status_tractor_only'));
        $data = $request->validate([
            'status' => ['required', Rule::in(self::TARGETS)],
            'note' => ['required', 'string', 'max:500'],
        ]);
        $to = $data['status'];
        $from = $booking->tractorStage();
        abort_if($from === $to || ($to === 'open' && $booking->status === BookingStatus::Pending), 422, __('messages.admin_status_same'));
        if (in_array($to, ['ready', 'in_progress', 'completed'], true)) {
            abort_if($booking->provider_id === null || $booking->operator_id === null, 422, __('messages.admin_status_needs_taker'));
        }
        $people = array_filter([$booking->customer, $booking->provider, $booking->operator]);

        match ($to) {
            'open' => $this->reopen($booking),
            'ready' => $this->ready($booking),
            'in_progress' => $this->inProgress($booking),
            'completed' => $this->complete($booking),
            'cancelled' => $this->cancel($booking),
        };
        $booking->refresh()->load(['customer', 'provider', 'operator', 'category', 'payments']);

        AdminAudit::record($request->user(), AdminAction::BookingStatusChanged, AdminAudit::BOOKING, $booking->id, $booking->reference, [
            'from' => $from,
            'to' => $to,
            'note' => $data['note'],
        ]);
        // Everyone who was on the job before the move, and whoever is now.
        $this->life->notify([...$people, $booking->customer, $booking->provider, $booking->operator], 'admin_status_changed', $booking, [
            'to' => $to,
            'note' => $data['note'],
        ]);

        return app(AdminController::class)->showBooking($booking);
    }

    /** A bank transfer reached our account: the payment is held and the job is ready. */
    public function paymentReceived(Request $request, Payment $payment): PaymentResource
    {
        abort_unless($payment->isPendingBankTransfer(), 422, __('messages.payment_not_pending'));
        $payment = $this->receive($payment);
        AdminAudit::record($request->user(), AdminAction::PaymentReceived, AdminAudit::PAYMENT, $payment->id, $payment->booking?->reference, [
            'booking_id' => $payment->booking_id,
            'amount' => (float) $payment->amount,
        ]);

        return PaymentResource::make($payment->load(['booking', 'payer', 'payee']));
    }

    /** Pending bank → held; a late-cancel fee settles at once, a job becomes ready. */
    private function receive(Payment $payment): Payment
    {
        $payment = $this->gateway->charge($payment->loadMissing('booking'));
        $booking = $payment->booking;
        if ($booking?->status === BookingStatus::Cancelled) {
            return $this->gateway->release($payment);
        }
        if ($booking) {
            $this->life->funded($booking);
        }

        return $payment;
    }

    private function receivePendingTransfers(Booking $job): void
    {
        foreach ($job->payments()->where('provider', Payment::PROVIDER_BANK)->where('status', PaymentStatus::Pending->value)->get() as $p) {
            $this->gateway->charge($p);
        }
    }

    private function refundHeld(Booking $job): void
    {
        foreach ($job->payments()->where('status', PaymentStatus::Held->value)->get() as $p) {
            $this->gateway->refund($p);
        }
        $this->life->voidPendingTransfers($job, 'admin');
    }

    /** Back in the nearby feed as the farmer ordered it. */
    private function reopen(Booking $job): void
    {
        $taker = $job->provider_id;
        DB::transaction(function () use ($job) {
            $this->refundHeld($job);
            $job->acceptedOffer?->update(['status' => JobOffer::WITHDRAWN, 'responded_at' => now()]);
            $this->life->closeLeftovers($job);
            $job->update([
                'status' => BookingStatus::Pending->value,
                'provider_id' => null,
                'accepted_offer_id' => null,
                'equipment_id' => null,
                'price_per_ha' => null,
                'start_date' => null,
                'end_date' => null,
                'agreed_price' => null,
                'price_agreed_at' => null,
                'scheduled_for' => $job->window_start ? Carbon::parse($job->window_start->toDateString(), 'Asia/Baku')->setTime(8, 0)->utc() : null,
                'funding_due_at' => null,
                'operator_id' => null,
                'operator_rate_per_ha' => null,
                'operator_assigned_at' => null,
                'proposed_start_date' => null,
                'proposed_end_date' => null,
                'dates_proposed_by' => null,
                'started_at' => null,
                'provider_done_at' => null,
                'customer_done_at' => null,
                'actual_hectares' => null,
                'final_price' => null,
                'completed_at' => null,
                'cancelled_at' => null,
                'cancellation_reason' => null,
                'cancellation_fee' => null,
                'reminders' => null,
            ]);
        });
        $job->refresh()->load(['customer', 'category']);
        BookingConversation::syncParticipants($job);
        $owners = TractorMatching::ownersFor($job)->reject(fn (User $u) => $u->id === $taker);
        if ($owners->isNotEmpty()) {
            Notification::send($owners, new TractorJobNotification('tractor_job_nearby', $job));
        }
    }

    private function ready(Booking $job): void
    {
        DB::transaction(function () use ($job) {
            $this->receivePendingTransfers($job);
            $job->update([
                'status' => BookingStatus::Scheduled->value,
                'started_at' => null,
                'provider_done_at' => null,
                'customer_done_at' => null,
                'completed_at' => null,
                'cancelled_at' => null,
                'cancellation_reason' => null,
                'cancellation_fee' => null,
            ]);
        });
    }

    private function inProgress(Booking $job): void
    {
        DB::transaction(function () use ($job) {
            $this->receivePendingTransfers($job);
            $job->update([
                'status' => BookingStatus::InProgress->value,
                'started_at' => $job->started_at ?? now(),
                'provider_done_at' => null,
                'customer_done_at' => null,
                'completed_at' => null,
                'cancelled_at' => null,
                'cancellation_reason' => null,
                'cancellation_fee' => null,
            ]);
        });
    }

    /** Settled as if both sides confirmed: billed on the hectares worked, the rest returned. */
    private function complete(Booking $job): void
    {
        $this->receivePendingTransfers($job);
        $job->update([
            // settle() skips a job already completed; anything else moves.
            'status' => BookingStatus::InProgress->value,
            'started_at' => $job->started_at ?? now(),
            'provider_done_at' => $job->provider_done_at ?? now(),
            'customer_done_at' => $job->customer_done_at ?? now(),
            'cancelled_at' => null,
            'cancellation_reason' => null,
            'cancellation_fee' => null,
        ]);
        $this->life->settle($job);
    }

    private function cancel(Booking $job): void
    {
        DB::transaction(function () use ($job) {
            $this->refundHeld($job);
            $job->update([
                'status' => BookingStatus::Cancelled->value,
                'cancelled_at' => now(),
                'cancellation_reason' => 'admin',
                'cancellation_fee' => null,
            ]);
            $this->life->closeLeftovers($job);
        });
    }
}
