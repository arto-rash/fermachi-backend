<?php

namespace App\Http\Resources;

use App\Enums\BookingStatus;
use App\Models\TractorService;
use App\Support\Cities;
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
            // Tractor jobs (FLOWS.md "Traktor işi"); absent on other kinds.
            ...($this->isTractorJob() ? $this->tractorFields($request) : []),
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
                // The field to work: drawn with the order, else the farm's.
                'boundary' => $this->location_boundary ?? ($this->relationLoaded('farm') ? $this->farm?->boundary : null),
                // The nearest place on our list, so a pin with no farm still reads "Lənkəran".
                'region_label' => $this->location_lat !== null ? Cities::name(Cities::nearest((float) $this->location_lat, (float) $this->location_lng)) : null,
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
            'has_my_review' => $this->whenLoaded('reviews', fn () => $request->user() !== null && ($this->isTractorJob()
                // A tractor job: everyone I can rate, rated.
                ? collect($this->resource->reviewTargetsFor($request->user()))->every('reviewed')
                : $this->reviews->contains('reviewer_id', $request->user()->id))),
            'customer' => UserResource::make($this->whenLoaded('customer')),
            'provider' => UserResource::make($this->whenLoaded('provider')),
            'farm' => FarmResource::make($this->whenLoaded('farm')),
            'category' => CategoryResource::make($this->whenLoaded('category')),
            'listing' => ListingResource::make($this->whenLoaded('listing')),
        ];
    }

    /** @return array<string, mixed> */
    private function tractorFields(Request $request): array
    {
        $viewer = $request->user();
        $ha = (float) $this->estimated_hectares;
        $e = $this->relationLoaded('equipment') ? $this->equipment : null;

        return [
            'stage' => $this->tractorStage(),
            // How the farmer pays: cash | bank_transfer | card, null before.
            'payment_method' => $this->relationLoaded('payments')
                ? $this->payments->sortByDesc('id')->first(fn ($p) => ($p->status->value ?? $p->status) !== 'failed')?->method?->value
                : null,
            'window_start' => $this->window_start?->toDateString(),
            'window_end' => $this->window_end?->toDateString(),
            'price_min_per_ha' => $this->price_min_per_ha !== null ? (float) $this->price_min_per_ha : null,
            'price_max_per_ha' => $this->price_max_per_ha !== null ? (float) $this->price_max_per_ha : null,
            'price_per_ha' => $this->price_per_ha !== null ? (float) $this->price_per_ha : null,
            // First come, first served: the price the farmer ordered at.
            'offered_price_per_ha' => $this->offered_price_per_ha !== null ? (float) $this->offered_price_per_ha : null,
            'offered_total' => $this->offered_price_per_ha !== null ? round($ha * (float) $this->offered_price_per_ha, 2) : null,
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'proposed_start_date' => $this->proposed_start_date?->toDateString(),
            'proposed_end_date' => $this->proposed_end_date?->toDateString(),
            'dates_proposed_by' => $this->dates_proposed_by,
            'funding_due_at' => $this->funding_due_at?->toIso8601String(),
            'operator_rate_per_ha' => $this->operator_rate_per_ha !== null ? (float) $this->operator_rate_per_ha : null,
            'operator_pay' => $this->operator_rate_per_ha !== null ? $this->resource->operatorPay() : null,
            // Billing: hectares billed (actual, capped at paid), the owner's
            // net after the operator and the commission, and any refund.
            'billed_hectares' => $this->resource->billedHectares(),
            'owner_net' => $this->resource->providerNet(),
            // Cancelled: the commission comes out of the late-cancel fee, if any.
            'commission_amount' => ($base = $this->status === BookingStatus::Cancelled ? $this->cancellation_fee : $this->resource->chargeBase()) !== null
                ? round((float) $base * $this->resource->commissionRate(), 2) : null,
            'refunded_amount' => $this->relationLoaded('payments')
                ? round((float) $this->payments->sum(fn ($p) => (float) $p->refunded_amount), 2)
                : null,
            'review_targets' => $viewer && $this->status === BookingStatus::Completed
                ? array_map(fn ($t) => array_diff_key($t, ['direction' => 1]), $this->resource->reviewTargetsFor($viewer))
                : [],
            'offers_count' => $this->offers_count ?? null,
            'reference_price_per_ha' => ($ref = TractorService::where('category_id', $this->category_id)->value('reference_price_per_ha')) !== null ? (float) $ref : null,
            'my_role' => match (true) {
                $viewer === null => null,
                $viewer->id === $this->customer_id => 'customer',
                $viewer->id === $this->provider_id => 'provider',
                $viewer->id === $this->operator_id => 'operator',
                default => null,
            },
            'tractor' => $e ? [
                'id' => $e->id, 'name' => $e->name, 'make' => $e->make, 'model' => $e->model,
                'year' => $e->year, 'horsepower' => $e->horsepower, 'plate_number' => $e->plate_number,
            ] : null,
            'operator' => $this->operatorFor($request),
            // Open-jobs feed only: whether I can take it (else why), which of
            // my tractors fit, my widest radius.
            'can_take' => $this->when(isset($this->can_take), fn () => (bool) $this->can_take),
            'cannot_take_reason' => $this->when(isset($this->can_take), fn () => $this->cannot_take_reason),
            'reach_km' => $this->when(isset($this->can_take), fn () => $this->reach_km),
            'matching_equipment' => $this->when(isset($this->matching_equipment), fn () => $this->matching_equipment),
            'my_offer' => $this->when($this->resource->relationLoaded('my_offer') || array_key_exists('my_offer', $this->resource->getAttributes()), fn () => $this->my_offer ? JobOfferResource::make($this->my_offer) : null),
        ];
    }

    /**
     * The operator, as the viewer may see them: the farmer gets their phone
     * only once the job is funded (ready); before that, name and rating.
     *
     * @return array<string, mixed>|null
     */
    private function operatorFor(Request $request): ?array
    {
        if (! $this->relationLoaded('operator') || ! $this->operator) {
            return null;
        }
        $data = UserResource::make($this->operator)->resolve($request);
        $viewer = $request->user();
        $funded = in_array($this->tractorStage(), ['ready', 'in_progress', 'awaiting_confirmation', 'completed'], true);
        if ($viewer?->id === $this->customer_id && ! $funded) {
            $data['phone'] = null;
            $data['email'] = null;
        }

        return $data;
    }
}
