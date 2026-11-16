<?php

namespace App\Services\Ai;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\AiSubscription;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\AiPlanNotification;
use App\Services\Payment\PaymentGateway;
use App\Services\Payment\United\UnitedPaymentClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Who may use Köməkçi, and the money side of Pro (FLOWS.md "Köməkçi").
 *
 * - Trial: once per member, `ai.trial_days` free, no card. Starts when the
 *   member chooses to.
 * - Pro: a card payment through United's hosted page saves the card; the
 *   first month costs `ai.pro_first_price`, later months `ai.pro_price`,
 *   charged from the saved card by `ai:renew-subscriptions`.
 * - `users.ai_premium_until` is the one date that grants access, for both.
 */
class AiPlan
{
    public function __construct(private readonly PaymentGateway $gateway) {}

    /** trial | pro | none */
    public function access(User $user): string
    {
        if (! $user->ai_premium_until?->isFuture()) {
            return 'none';
        }

        return $user->aiSubscription && in_array($user->aiSubscription->status, [AiSubscription::ACTIVE, AiSubscription::PAST_DUE, AiSubscription::CANCELED], true)
            ? 'pro' : 'trial';
    }

    public function canStartTrial(User $user): bool
    {
        return $user->ai_trial_started_at === null && ! $user->ai_premium_until?->isFuture();
    }

    /** The price of the next payment: the discount applies to a first-ever one. */
    public function nextPrice(User $user): float
    {
        $paidBefore = Payment::where('payer_id', $user->id)
            ->where('metadata->purpose', 'ai_subscription')
            ->whereIn('status', [PaymentStatus::Completed->value, PaymentStatus::Held->value])
            ->exists();

        return (float) ($paidBefore ? config('ai.pro_price') : config('ai.pro_first_price'));
    }

    public function summary(User $user): array
    {
        $sub = $user->aiSubscription;
        $access = $this->access($user);

        return [
            'access' => $access,
            'until' => $user->ai_premium_until?->toIso8601String(),
            'can_start_trial' => $this->canStartTrial($user),
            'trial_days' => (int) config('ai.trial_days'),
            'price' => (float) config('ai.pro_price'),
            'first_price' => (float) config('ai.pro_first_price'),
            'next_price' => $this->nextPrice($user),
            'subscription' => $sub ? [
                'status' => $sub->status,
                'renews' => $sub->status === AiSubscription::ACTIVE && ! $sub->cancel_at_period_end && $sub->card_uid !== null,
                'card' => $sub->masked_pan,
                'period_end' => $sub->current_period_end?->toIso8601String(),
            ] : null,
        ];
    }

    public function startTrial(User $user): void
    {
        abort_unless($this->canStartTrial($user), 409, __('messages.ai_trial_used'));
        $user->forceFill([
            'ai_trial_started_at' => now(),
            'ai_premium_until' => now()->addDays((int) config('ai.trial_days')),
        ])->save();
    }

    /**
     * Start a Pro payment: returns the payment, carrying United's page URL in
     * `metadata.checkout_url`. With the stub gateway (local, tests) it is paid
     * at once and Pro is already active.
     */
    public function checkout(User $user): Payment
    {
        $amount = $this->nextPrice($user);
        $payment = Payment::create([
            'booking_id' => null,
            'payer_id' => $user->id,
            'payee_id' => null,
            'amount' => $amount,
            'commission_amount' => $amount, // all of it is platform revenue
            'payout_amount' => 0,
            'currency' => 'AZN',
            'method' => PaymentMethod::Card->value,
            'status' => PaymentStatus::Pending->value,
            'metadata' => ['purpose' => 'ai_subscription', 'add_card' => true, 'description' => 'Köməkçi Pro'],
        ]);

        $payment = $this->gateway->charge($payment);
        if ($payment->status === PaymentStatus::Held) {
            $this->activate($payment);
        }

        return $payment->fresh();
    }

    /**
     * A Pro payment went through (PaymentSettler, or a renewal): book it as
     * platform revenue, extend access by one period, keep the saved card.
     */
    public function activate(Payment $payment): void
    {
        DB::transaction(function () use ($payment) {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if (($payment->metadata['activated'] ?? false) === true) {
                return; // webhook and return page both settle; extend once
            }
            $user = User::findOrFail($payment->payer_id);

            $from = $user->ai_premium_until?->isFuture() ? $user->ai_premium_until : now();
            $until = Carbon::parse($from)->addDays((int) config('ai.pro_period_days'));
            $user->forceFill(['ai_premium_until' => $until])->save();

            $card = $this->savedCard($user);
            $sub = AiSubscription::firstOrNew(['user_id' => $user->id]);
            $sub->fill([
                'status' => AiSubscription::ACTIVE,
                'current_period_end' => $until,
                'cancel_at_period_end' => false,
                'failed_attempts' => 0,
            ] + ($card ? ['card_uid' => $card['cardUID'], 'masked_pan' => $card['maskedPan'] ?? null] : []))->save();

            $payment->forceFill([
                'status' => PaymentStatus::Completed->value,
                'processed_at' => now(),
                'commission_amount' => $payment->amount,
                'payout_amount' => 0,
                'metadata' => array_merge($payment->metadata ?? [], ['activated' => true, 'period_end' => $until->toIso8601String()]),
            ])->save();
        });
    }

    /** Stop renewing; Pro stays until the paid period ends. */
    public function cancel(User $user): void
    {
        $sub = $user->aiSubscription;
        abort_unless($sub && $sub->status === AiSubscription::ACTIVE, 404);
        $sub->update(['cancel_at_period_end' => true, 'status' => AiSubscription::CANCELED]);
    }

    /** Turn renewal back on for a cancelled, still-running subscription. */
    public function resume(User $user): void
    {
        $sub = $user->aiSubscription;
        abort_unless($sub && $sub->status === AiSubscription::CANCELED && $sub->current_period_end?->isFuture(), 404);
        $sub->update(['cancel_at_period_end' => false, 'status' => AiSubscription::ACTIVE]);
    }

    /**
     * Charge one due subscription from its saved card. Returns true when paid.
     * A decline keeps access through the grace days, then Pro ends.
     */
    public function renew(AiSubscription $sub): bool
    {
        $user = $sub->user;
        $amount = (float) config('ai.pro_price');
        $ref = 'AIP-'.$sub->id.'-'.now()->format('Ymd').'-'.Str::upper(Str::random(4));
        $approved = false;
        $providerRef = null;
        $response = null;

        if ($sub->card_uid && config('app.payment_provider', env('PAYMENT_PROVIDER', 'stub')) === 'united') {
            try {
                $response = app(UnitedPaymentClient::class)->purchaseWithSavedCard($sub->card_uid, $amount, $ref, $user->id, 'Köməkçi Pro');
                $approved = strtolower((string) ($response['status'] ?? '')) === 'approved';
                $providerRef = isset($response['transactionId']) ? (string) $response['transactionId'] : null;
            } catch (\Throwable $e) {
                report($e);
            }
        } elseif ($sub->card_uid) {
            $approved = true; // stub rail: local and tests
            $providerRef = 'stub_'.Str::random(12);
        }

        $sub->forceFill(['last_attempt_at' => now()])->save();

        if ($approved) {
            $payment = Payment::create([
                'booking_id' => null, 'payer_id' => $user->id, 'payee_id' => null, 'reference' => $ref,
                'amount' => $amount, 'commission_amount' => $amount, 'payout_amount' => 0, 'currency' => 'AZN',
                'method' => PaymentMethod::Card->value, 'provider' => $sub->card_uid ? 'united' : 'stub',
                'provider_reference' => $providerRef, 'status' => PaymentStatus::Held->value,
                'metadata' => ['purpose' => 'ai_subscription', 'renewal' => true, 'response' => $response],
            ]);
            $this->activate($payment);
            $user->notify(new AiPlanNotification('ai_pro_renewed', ['amount' => $this->money($amount)]));

            return true;
        }

        $failed = $sub->failed_attempts + 1;
        $graceOver = $sub->current_period_end && $sub->current_period_end->copy()->addDays((int) config('ai.pro_grace_days'))->isPast();
        if ($graceOver) {
            $sub->forceFill(['status' => AiSubscription::EXPIRED, 'failed_attempts' => $failed])->save();
            $user->notify(new AiPlanNotification('ai_pro_ended'));
        } else {
            $sub->forceFill(['status' => AiSubscription::PAST_DUE, 'failed_attempts' => $failed])->save();
            // Access runs on through the grace days, so the member can fix it.
            $user->forceFill(['ai_premium_until' => $sub->current_period_end->copy()->addDays((int) config('ai.pro_grace_days'))])->save();
            if ($failed === 1) {
                $user->notify(new AiPlanNotification('ai_pro_payment_failed', ['amount' => $this->money($amount)]));
            }
        }

        return false;
    }

    /** The card United saved for this member at checkout, newest last. */
    private function savedCard(User $user): ?array
    {
        if (config('app.payment_provider', env('PAYMENT_PROVIDER', 'stub')) !== 'united') {
            return ['cardUID' => 'stub-card-'.$user->id, 'maskedPan' => '416973******6542'];
        }
        try {
            $cards = app(UnitedPaymentClient::class)->customerCards($user->id);

            return $cards ? end($cards) : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    private function money(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }
}
