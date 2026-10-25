<?php

namespace App\Http\Resources;

use App\Http\Controllers\Api\SiteSettingsController;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'booking_id' => $this->booking_id,
            // Admin lists eager-load these so a payment links to its order and people.
            'booking' => $this->whenLoaded('booking', fn () => $this->booking ? [
                'id' => $this->booking->id,
                'reference' => $this->booking->reference,
                'status' => $this->booking->status?->value,
            ] : null),
            'payer' => $this->whenLoaded('payer', fn () => $this->payer ? ['id' => $this->payer->id, 'name' => $this->payer->name] : null),
            'payee' => $this->whenLoaded('payee', fn () => $this->payee ? ['id' => $this->payee->id, 'name' => $this->payee->name] : null),
            'amount' => (float) $this->amount,
            'commission_amount' => $this->commission_amount !== null ? (float) $this->commission_amount : null,
            // Cash tractor jobs: the farmer paid the owner, so the owner owes
            // us commission_amount.
            'commission_owed' => (bool) $this->commission_owed,
            'payout_amount' => $this->payout_amount !== null ? (float) $this->payout_amount : null,
            // Tractor jobs: the operator's share of the escrow.
            'operator_payout_amount' => $this->operator_payout_amount !== null ? (float) $this->operator_payout_amount : null,
            'currency' => $this->currency,
            'method' => $this->method?->value,
            'provider' => $this->provider,
            'provider_reference' => $this->provider_reference,
            'status' => $this->status?->value,
            // What the charge was for (booking_payment | listing_premium |
            // ai_subscription | cancellation_fee …), for the billing history.
            'purpose' => is_array($this->metadata) ? ($this->metadata['purpose'] ?? null) : null,
            // Redirect-based providers (United Payment): the hosted page the buyer
            // must be sent to. Present while a payment is `processing`.
            'checkout_url' => is_array($this->metadata) ? ($this->metadata['checkout_url'] ?? null) : null,
            // A bank transfer: where the farmer sends it (admin contact settings).
            'bank_details' => $this->provider === Payment::PROVIDER_BANK ? SiteSettingsController::bankDetails() : null,
            'processed_at' => $this->processed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'refunded_at' => $this->refunded_at?->toIso8601String(),
            'refunded_amount' => $this->refunded_amount !== null ? (float) $this->refunded_amount : null,
        ];
    }
}
