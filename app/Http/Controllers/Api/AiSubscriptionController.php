<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * @group FermachiAI (subscription)
 *
 * A member subscribes to FermachiAI for a flat monthly fee to remove the free
 * monthly message quota. The fee is a platform charge (all platform revenue, no
 * payout) recorded as a Payment. Payments are not wired yet, so this stub-
 * activates the subscription; buying again while active stacks another month.
 */
class AiSubscriptionController extends Controller
{
    public function subscribe(Request $request): UserResource
    {
        $user = $request->user();
        $price = (float) config('marketplace.ai_monthly_price', 5);
        $days = (int) config('marketplace.ai_period_days', 30);

        Payment::create([
            'booking_id' => null,
            'payer_id' => $user->id,
            'payee_id' => null,
            'amount' => $price,
            'commission_amount' => $price, // the whole fee is platform revenue
            'payout_amount' => 0,
            'currency' => 'AZN',
            'method' => PaymentMethod::Card->value,
            'provider' => config('app.payment_provider', env('PAYMENT_PROVIDER', 'stub')),
            'provider_reference' => 'stub_'.Str::random(16),
            'status' => PaymentStatus::Completed->value,
            'processed_at' => now(),
            'metadata' => [
                'purpose' => 'ai_subscription',
                'days' => $days,
            ],
        ]);

        // Extend from the later of now or the unexpired current window.
        $base = ($user->ai_premium_until && $user->ai_premium_until->isFuture())
            ? $user->ai_premium_until
            : now();

        $user->forceFill(['ai_premium_until' => $base->copy()->addDays($days)])->save();

        return UserResource::make($user->fresh()->load('roles'));
    }
}
