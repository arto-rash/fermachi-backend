<?php

namespace App\Services;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\JobOffer;
use App\Models\OperatorInvite;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\TractorJobNotification;
use App\Services\Payment\PaymentGateway;
use App\Support\BookingConversation;
use App\Support\TractorMatching;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * The money moments of a tractor job (FLOWS.md "Traktor işi" → Money):
 * funding makes it ready, the farmer's confirmation settles it on the hectares
 * actually worked (capped at what was paid), and an owner backing out reopens
 * it for other offers.
 */
class TractorJobLifecycle
{
    public function __construct(private readonly PaymentGateway $gateway) {}

    /** Escrow is held: the job is ready, owner and operator are told. */
    public function funded(Booking $job): void
    {
        if (! $job->isTractorJob() || $job->status !== BookingStatus::Accepted) {
            return;
        }
        $job->update(['status' => BookingStatus::Scheduled->value]);
        $job->loadMissing(['provider', 'operator', 'category']);
        $this->notify([$job->provider, $job->operator], 'tractor_funded', $job);
    }

    /**
     * Both sides are done: bill min(actual, paid) hectares, refund the rest,
     * split the bill (operator pay, commission, owner) and release it. A cash
     * job runs the same bookkeeping (OfflinePaymentGateway): the "refund"
     * lowers what the farmer hands over, and the commission stays owed.
     */
    public function settle(Booking $job): void
    {
        $escrow = DB::transaction(function () use ($job) {
            $job = Booking::whereKey($job->id)->lockForUpdate()->firstOrFail();
            if ($job->status === BookingStatus::Completed) {
                return null;
            }
            $escrow = $job->payments()->where('status', PaymentStatus::Held->value)->first();

            $ha = $job->billedHectares();
            $billed = round($ha * (float) $job->price_per_ha, 2);
            $job->update([
                'status' => BookingStatus::Completed->value,
                'final_price' => $billed,
                'completed_at' => now(),
            ]);

            if ($escrow) {
                $refund = round((float) $escrow->amount - (float) $escrow->refunded_amount - $billed, 2);
                if ($refund > 0.009) {
                    $escrow = $this->gateway->refund($escrow, $refund);
                }
                $commission = round($billed * $job->commissionRate(), 2);
                $operator = $job->operatorPay();
                $escrow->forceFill([
                    'commission_amount' => $commission,
                    'operator_payout_amount' => $operator,
                    'operator_id' => $operator > 0 ? $job->operator_id : null,
                    'payout_amount' => round($billed - $commission - $operator, 2),
                ])->save();
                $escrow = $this->gateway->release($escrow);
            }

            return $escrow;
        });

        $job->refresh()->load(['customer', 'provider', 'operator', 'category']);
        // Cash: nothing went through us. The farmer pays the owner the bill,
        // and the owner owes our commission.
        if ($escrow?->provider === Payment::PROVIDER_CASH) {
            $job->customer?->notify(new TractorJobNotification('tractor_completed_cash', $job, ['billed' => $this->money($job->final_price)]));
            $job->provider?->notify(new TractorJobNotification('tractor_cash_due', $job, [
                'billed' => $this->money($job->final_price),
                'commission' => $this->money($escrow->commission_amount),
            ]));

            return;
        }
        $refunded = (float) ($escrow?->refunded_amount ?? 0);
        $job->customer?->notify(new TractorJobNotification($refunded > 0 ? 'tractor_completed_refund' : 'tractor_completed', $job, [
            'billed' => $this->money($job->final_price),
            'refund' => $this->money($refunded),
        ]));
        if ($escrow) {
            $job->provider?->notify(new TractorJobNotification('tractor_paid', $job, ['amount' => $this->money($escrow->payout_amount)]));
            if ($job->operator && $job->operator_id !== $job->provider_id && (float) $escrow->operator_payout_amount > 0) {
                $job->operator->notify(new TractorJobNotification('tractor_paid', $job, ['amount' => $this->money($escrow->operator_payout_amount)]));
            }
        }
    }

    /**
     * The owner backs out before the work: the job reopens for offers with
     * the farmer's original window, the escrow goes back, the operator's off.
     */
    public function ownerWithdrew(Booking $job, User $owner, ?string $reason): void
    {
        $operator = $job->operator;
        $this->strikeIfLate($owner, $job);

        DB::transaction(function () use ($job, $reason) {
            foreach ($job->payments()->where('status', PaymentStatus::Held->value)->get() as $p) {
                $this->gateway->refund($p);
            }
            $this->voidPendingTransfers($job, 'owner_withdrew');
            $job->acceptedOffer?->update(['status' => JobOffer::WITHDRAWN, 'responded_at' => now()]);
            $this->closeInvites($job);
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
                'cancellation_reason' => $reason,
                'reminders' => null,
            ]);
        });

        $job->refresh()->load(['customer', 'category']);
        // The owner (and their operator) leave the job's chat.
        BookingConversation::syncParticipants($job);
        $job->customer?->notify(new TractorJobNotification('tractor_owner_withdrew', $job));
        if ($operator && $operator->id !== $owner->id) {
            $operator->notify(new TractorJobNotification('tractor_cancelled', $job));
        }
        // Tell the other owners nearby it's open again.
        $owners = TractorMatching::ownersFor($job)->reject(fn (User $u) => $u->id === $owner->id);
        if ($owners->isNotEmpty()) {
            Notification::send($owners, new TractorJobNotification('tractor_job_nearby', $job));
        }
    }

    /**
     * A declared bank transfer on a job that ended or reopened can't fund it
     * any more: it's closed (failed, `metadata.voided`). If the money did
     * arrive, an admin returns it by hand.
     */
    public function voidPendingTransfers(Booking $job, string $why = 'cancelled'): void
    {
        foreach ($job->payments()->where('provider', Payment::PROVIDER_BANK)->where('status', PaymentStatus::Pending->value)->get() as $p) {
            $p->forceFill(['status' => PaymentStatus::Failed->value, 'metadata' => [...($p->metadata ?? []), 'voided' => $why]])->save();
        }
    }

    /** The job ended (cancelled or expired): pending offers and invites close with it. */
    public function closeLeftovers(Booking $job): void
    {
        $job->offers()->where('status', JobOffer::PENDING)->update(['status' => JobOffer::EXPIRED, 'responded_at' => now()]);
        $this->closeInvites($job);
    }

    /** Backing out inside the free-cancel window counts against you. */
    public function strikeIfLate(User $user, Booking $job): void
    {
        $deadline = $job->cancellationDeadline();
        if ($deadline !== null && now()->gt($deadline)) {
            $user->increment('tractor_strikes');
        }
    }

    private function closeInvites(Booking $job): void
    {
        $job->operatorInvites()->where('status', OperatorInvite::PENDING)->update(['status' => OperatorInvite::CANCELLED, 'responded_at' => now()]);
    }

    /** @param array<int, User|null> $users */
    public function notify(array $users, string $type, Booking $job, array $params = []): void
    {
        $seen = [];
        foreach ($users as $u) {
            if ($u && ! isset($seen[$u->id])) {
                $seen[$u->id] = true;
                $u->notify(new TractorJobNotification($type, $job, $params));
            }
        }
    }

    private function money(mixed $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    }
}
