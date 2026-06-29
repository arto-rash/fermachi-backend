<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ListingResource;
use App\Models\Listing;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * @group Listings (premium)
 *
 * A listing owner promotes a listing to "premium" for a flat monthly fee; it
 * then floats to the top of discovery until `premium_until` passes, after which
 * it quietly lapses and the owner can buy another month. Buying again while
 * still premium stacks a further month on top.
 *
 * The fee is a platform charge (the whole amount is platform revenue, so there
 * is no payee or payout) and settles immediately rather than going into escrow.
 * It is recorded as a Payment through the configured provider (stubbed in dev).
 */
class ListingPremiumController extends Controller
{
    public function store(Request $request, Listing $listing): ListingResource
    {
        // Owner only (admins pass via ListingPolicy::before()).
        $this->authorize('update', $listing);

        $price = (float) config('marketplace.premium_monthly_price', 5);
        $days = (int) config('marketplace.premium_period_days', 30);
        $currency = $listing->currency ?: 'AZN';

        Payment::create([
            'booking_id' => null,
            'payer_id' => $request->user()->id,
            'payee_id' => null,
            'amount' => $price,
            'commission_amount' => $price, // the whole fee is platform revenue
            'payout_amount' => 0,
            'currency' => $currency,
            'method' => PaymentMethod::Card->value,
            'provider' => config('app.payment_provider', env('PAYMENT_PROVIDER', 'stub')),
            'provider_reference' => 'stub_'.Str::random(16),
            'status' => PaymentStatus::Completed->value,
            'processed_at' => now(),
            'metadata' => [
                'purpose' => 'listing_premium',
                'listing_id' => $listing->id,
                'days' => $days,
            ],
        ]);

        // Extend from the later of "now" or the unexpired current window, so a
        // second purchase adds another month instead of resetting it.
        $base = ($listing->premium_until && $listing->premium_until->isFuture())
            ? $listing->premium_until
            : now();

        $listing->update(['premium_until' => $base->copy()->addDays($days)]);

        return ListingResource::make($listing->load(['provider', 'category']));
    }
}
