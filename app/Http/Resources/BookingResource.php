<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BookingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'conversation_id' => $this->conversation_id,
            'kind' => $this->kind?->value,
            'status' => $this->status?->value,
            // Admin lists only: why the work inbox flagged this booking.
            'attention_reason' => $this->when($this->attention_reason !== null, fn () => $this->attention_reason),
            // Set when the order settles a won auction (5% commission, pay-by deadline).
            'auction_id' => $this->auction_id,
            'auction_payment_due_at' => $this->whenLoaded('auction', fn () => $this->auction?->payment_due_at?->toIso8601String()),
            'is_open' => $this->listing_id === null && $this->provider_id === null
                && $this->status?->value === 'pending',
            'distance_km' => isset($this->distance_km) ? round((float) $this->distance_km, 2) : null,
            'currency' => $this->currency,
            'estimated_hectares' => $this->estimated_hectares !== null ? (float) $this->estimated_hectares : null,
            'actual_hectares' => $this->actual_hectares !== null ? (float) $this->actual_hectares : null,
            'estimated_hours' => $this->estimated_hours,
            'actual_hours' => $this->actual_hours,
            'quantity' => $this->quantity !== null ? (float) $this->quantity : null,
            'unit_price' => $this->unit_price !== null ? (float) $this->unit_price : null,
            'quoted_price' => $this->quoted_price !== null ? (float) $this->quoted_price : null,
            'agreed_price' => $this->agreed_price !== null ? (float) $this->agreed_price : null,
            'price_proposed_by' => $this->price_proposed_by,
            'price_agreed_at' => $this->price_agreed_at?->toIso8601String(),
            'final_price' => $this->final_price !== null ? (float) $this->final_price : null,
            // Late-cancellation fee owed (set when cancelling inside the window).
            'cancellation_fee' => $this->cancellation_fee !== null ? (float) $this->cancellation_fee : null,
            // Goods delivery: pickup (free) | seller_delivery (fee below) | platform (soon).
            'delivery_method' => $this->delivery_method,
            'delivery_fee' => $this->delivery_fee !== null ? (float) $this->delivery_fee : null,
            // What the customer owes right now: transaction value + buyer fee
            // (or the cancellation fee at face value).
            'total_due' => $this->totalDue(),
            // Buyer-side commission (0 today; the buyer pays no service fee).
            'buyer_commission_rate' => $this->buyerCommissionRate(),
            'buyer_fee' => $this->buyerFee(),
            // Seller-side commission rate and the provider's net after it.
            'commission_rate' => $this->commissionRate(),
            'provider_net' => $this->providerNet(),
            // Free cancellation deadline; later cancellations incur the fee.
            'cancellable_until' => $this->cancellationDeadline()?->toIso8601String(),
            // Earliest a job may be started (clients hide the start button until then).
            'startable_at' => $this->startWindowOpensAt()?->toIso8601String(),
            'location' => [
                'lat' => $this->location_lat !== null ? (float) $this->location_lat : null,
                'lng' => $this->location_lng !== null ? (float) $this->location_lng : null,
                'address' => $this->location_address,
            ],
            'notes' => $this->notes,
            'completion_notes' => $this->completion_notes,
            'cancellation_reason' => $this->cancellation_reason,
            'requested_at' => $this->requested_at?->toIso8601String(),
            'scheduled_for' => $this->scheduled_for?->toIso8601String(),
            // A pending schedule-change proposal awaiting the other side's consent.
            'proposed_scheduled_for' => $this->proposed_scheduled_for?->toIso8601String(),
            // Pending + scheduled time already passed → can no longer be accepted.
            'is_expired' => $this->isExpired(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            // Escrow + two-sided confirmation state.
            'provider_done_at' => $this->provider_done_at?->toIso8601String(),
            'customer_done_at' => $this->customer_done_at?->toIso8601String(),
            // Buyer has funded escrow (money held or already released).
            'is_funded' => $this->whenLoaded('payments', fn () => $this->payments
                ->contains(fn ($p) => in_array(($p->status->value ?? $p->status), ['held', 'completed'], true))),
            // Action-state flags so clients can hide done actions (pay/review).
            // is_paid = the escrow has been RELEASED to the provider.
            'is_paid' => $this->whenLoaded('payments', fn () => $this->payments
                ->contains(fn ($p) => ($p->status->value ?? $p->status) === 'completed')),
            'has_my_review' => $this->whenLoaded('reviews', fn () => $request->user() !== null
                && $this->reviews->contains('reviewer_id', $request->user()->id)),
            'customer' => UserResource::make($this->whenLoaded('customer')),
            'provider' => UserResource::make($this->whenLoaded('provider')),
            'farm' => FarmResource::make($this->whenLoaded('farm')),
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'listing' => ListingResource::make($this->whenLoaded('listing')),
        ];
    }
}
