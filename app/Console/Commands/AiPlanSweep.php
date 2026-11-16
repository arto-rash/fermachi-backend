<?php

namespace App\Console\Commands;

use App\Models\AiSubscription;
use App\Models\User;
use App\Notifications\AiPlanNotification;
use App\Services\Ai\AiPlan;
use Illuminate\Console\Command;

/**
 * Hourly Köməkçi Pro housekeeping: charge subscriptions whose month is up
 * (retried daily while past due), and tell trial users a day before and
 * when the free week ends.
 */
class AiPlanSweep extends Command
{
    protected $signature = 'ai:plan-sweep';

    protected $description = 'Renew Köməkçi Pro subscriptions and send trial reminders';

    public function handle(AiPlan $plan): int
    {
        $renewed = 0;
        $failed = 0;
        AiSubscription::query()
            ->whereIn('status', [AiSubscription::ACTIVE, AiSubscription::PAST_DUE])
            ->where('cancel_at_period_end', false)
            ->whereNotNull('card_uid')
            ->where('current_period_end', '<=', now())
            // One attempt a day while past due.
            ->where(fn ($q) => $q->whereNull('last_attempt_at')->orWhere('last_attempt_at', '<=', now()->subHours(23)))
            ->with('user')
            ->each(function (AiSubscription $sub) use ($plan, &$renewed, &$failed) {
                $plan->renew($sub) ? $renewed++ : $failed++;
            });

        // A cancelled subscription simply runs out.
        AiSubscription::where('status', AiSubscription::CANCELED)->where('current_period_end', '<=', now())
            ->update(['status' => AiSubscription::EXPIRED]);

        $price = rtrim(rtrim(number_format((float) config('ai.pro_first_price'), 2, '.', ''), '0'), '.');
        $trialUsers = fn () => User::query()->whereNotNull('ai_trial_started_at')->whereDoesntHave('aiSubscription');
        $trialUsers()->whereBetween('ai_premium_until', [now()->addHours(23), now()->addHours(24)])
            ->each(fn (User $u) => $u->notify(new AiPlanNotification('ai_trial_ending', ['price' => $price])));
        $trialUsers()->whereBetween('ai_premium_until', [now()->subHour(), now()])
            ->each(fn (User $u) => $u->notify(new AiPlanNotification('ai_trial_ended', ['price' => $price])));

        $this->info("Renewed {$renewed}, failed {$failed}.");

        return self::SUCCESS;
    }
}
