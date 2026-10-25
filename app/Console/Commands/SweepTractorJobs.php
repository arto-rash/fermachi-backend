<?php

namespace App\Console\Commands;

use App\Enums\BookingKind;
use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Models\Booking;
use App\Models\JobOffer;
use App\Models\OperatorInvite;
use App\Notifications\TractorJobNotification;
use App\Services\Payment\PaymentGateway;
use App\Services\TractorJobLifecycle;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Hourly tractor-job housekeeping (FLOWS.md "Traktor işi" → Sweeper). Every
 * reminder is sent once per job (keys in `bookings.reminders`), so the sweep
 * is safe to run as often as you like.
 */
class SweepTractorJobs extends Command
{
    protected $signature = 'tractor-jobs:sweep';

    protected $description = 'Tractor jobs: reminders, lapsed invites and windows, unfunded and operator-less cancels';

    /** @var array<string, int> */
    private array $counts = [];

    public function handle(TractorJobLifecycle $life, PaymentGateway $gateway): int
    {
        $this->openJobs($life);
        $this->lapsedInvites();
        $this->committedJobs($life, $gateway);

        // Offers on jobs that are no longer open can't be taken.
        $this->count('offers_expired', JobOffer::query()->where('status', JobOffer::PENDING)
            ->whereHas('booking', fn ($q) => $q->where('status', '!=', BookingStatus::Pending->value))
            ->update(['status' => JobOffer::EXPIRED, 'responded_at' => now()]));

        $this->info(collect($this->counts)->map(fn ($n, $k) => "$k $n")->join(', ') ?: 'Nothing to do.');

        return self::SUCCESS;
    }

    /** Open jobs: a nudge when nobody offered close to the window; closed once it's over. */
    private function openJobs(TractorJobLifecycle $life): void
    {
        $today = Carbon::now('Asia/Baku')->toDateString();
        $lead = (int) config('marketplace.tractor.funding_lead_days', 3);

        Booking::query()->where('kind', BookingKind::TractorJob->value)->where('status', BookingStatus::Pending->value)
            ->with(['customer', 'category'])
            ->withCount(['offers' => fn ($o) => $o->where('status', JobOffer::PENDING)])
            ->each(function (Booking $job) use ($today, $lead, $life) {
                if ($job->window_end->toDateString() < $today) {
                    $this->cancel($job, 'expired');
                    $life->closeLeftovers($job);
                    $job->customer?->notify(new TractorJobNotification('tractor_job_expired', $job));
                    $this->count('expired');

                    return;
                }
                if ($job->offers_count === 0 && $job->window_start->copy()->subDays($lead)->toDateString() <= $today) {
                    $this->once($job, 'no_offers', fn () => $job->customer?->notify(new TractorJobNotification('tractor_no_offers', $job)));
                }
            });
    }

    /** Invites nobody answered in time: the owner asks someone else. */
    private function lapsedInvites(): void
    {
        OperatorInvite::query()->where('status', OperatorInvite::PENDING)->where('expires_at', '<=', now())
            ->with(['owner', 'booking.category'])
            ->each(function (OperatorInvite $i) {
                $i->update(['status' => OperatorInvite::EXPIRED]);
                $i->owner?->notify(new TractorJobNotification('tractor_invite_expired', $i->booking));
                $this->count('invites_expired');
            });
    }

    /** Won jobs: find an operator, pay in time, and a heads-up the day before. */
    private function committedJobs(TractorJobLifecycle $life, PaymentGateway $gateway): void
    {
        Booking::query()->where('kind', BookingKind::TractorJob->value)
            ->whereIn('status', [BookingStatus::Accepted->value, BookingStatus::Scheduled->value])
            ->whereNotNull('start_date')
            ->with(['customer', 'provider', 'operator', 'category', 'payments'])
            ->each(function (Booking $job) use ($life, $gateway) {
                $starts = $job->workStartsAt();
                $now = now();

                if ($job->operator_id === null) {
                    if ($now->gte($starts)) {
                        $this->cancel($job, 'no_operator');
                        $this->refund($job, $gateway);
                        $life->voidPendingTransfers($job);
                        $life->closeLeftovers($job);
                        $life->notify([$job->customer, $job->provider], 'tractor_no_operator_cancelled', $job);
                        $this->count('no_operator_cancelled');

                        return;
                    }
                    foreach ([5, 2] as $days) {
                        if ($now->gte($starts->copy()->subDays($days))) {
                            $this->once($job, "needs_operator_$days", fn () => $job->provider?->notify(new TractorJobNotification('tractor_needs_operator', $job)));
                        }
                    }

                    return;
                }

                if ($job->status === BookingStatus::Accepted) {
                    // A declared bank transfer counts as paid here: the
                    // farmer did their part, an admin confirms it later.
                    if ($job->hasPendingBankTransfer()) {
                        return;
                    }
                    // Still unpaid the day before (or, taken at short notice,
                    // past its payment deadline): the slot goes back.
                    $cutoff = $starts->copy()->subDay();
                    if ($job->funding_due_at && $job->funding_due_at->gt($cutoff)) {
                        $cutoff = $job->funding_due_at;
                    }
                    if ($now->gte($cutoff)) {
                        $this->cancel($job, 'unfunded');
                        $life->closeLeftovers($job);
                        $life->notify([$job->customer, $job->provider, $job->operator], 'tractor_unfunded_cancelled', $job);
                        $this->count('unfunded_cancelled');

                        return;
                    }
                    $due = $job->funding_due_at;
                    if ($due && $now->gte($due->copy()->subDays(2))) {
                        $this->once($job, 'funding_due_2', fn () => $job->customer?->notify(new TractorJobNotification('tractor_funding_due', $job, ['date' => $due->copy()->setTimezone('Asia/Baku')->format('d.m.Y H:i')])));
                    }
                    if ($due && $now->gte($due)) {
                        $this->once($job, 'funding_due_0', fn () => $job->customer?->notify(new TractorJobNotification('tractor_funding_due', $job, ['date' => $due->copy()->setTimezone('Asia/Baku')->format('d.m.Y H:i')])));
                    }

                    return;
                }

                if ($now->gte($starts->copy()->subDay()) && $now->lt($starts)) {
                    $this->once($job, 'starts_tomorrow', fn () => $life->notify([$job->customer, $job->provider, $job->operator], 'tractor_starts_tomorrow', $job));
                }
            });
    }

    /** Run $send once per job for $key. */
    private function once(Booking $job, string $key, callable $send): void
    {
        $sent = $job->reminders ?? [];
        if (isset($sent[$key])) {
            return;
        }
        $send();
        $job->update(['reminders' => [...$sent, $key => now()->toIso8601String()]]);
        $this->count('reminders');
    }

    private function cancel(Booking $job, string $reason): void
    {
        $job->update([
            'status' => BookingStatus::Cancelled->value,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason,
        ]);
    }

    private function refund(Booking $job, PaymentGateway $gateway): void
    {
        foreach ($job->payments()->where('status', PaymentStatus::Held->value)->get() as $p) {
            $gateway->refund($p);
        }
    }

    private function count(string $key, int $n = 1): void
    {
        if ($n > 0) {
            $this->counts[$key] = ($this->counts[$key] ?? 0) + $n;
        }
    }
}
