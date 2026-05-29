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
            'status' => $this->status?->value,
            'currency' => $this->currency,
            'estimated_hectares' => $this->estimated_hectares !== null ? (float) $this->estimated_hectares : null,
            'actual_hectares' => $this->actual_hectares !== null ? (float) $this->actual_hectares : null,
            'estimated_hours' => $this->estimated_hours,
            'actual_hours' => $this->actual_hours,
            'quoted_price' => $this->quoted_price !== null ? (float) $this->quoted_price : null,
            'final_price' => $this->final_price !== null ? (float) $this->final_price : null,
            'notes' => $this->notes,
            'completion_notes' => $this->completion_notes,
            'cancellation_reason' => $this->cancellation_reason,
            'requested_at' => $this->requested_at?->toIso8601String(),
            'scheduled_for' => $this->scheduled_for?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'farmer' => UserResource::make($this->whenLoaded('farmer')),
            'owner' => UserResource::make($this->whenLoaded('owner')),
            'operator' => UserResource::make($this->whenLoaded('operator')),
            'farm' => FarmResource::make($this->whenLoaded('farm')),
            'service' => ServiceResource::make($this->whenLoaded('service')),
            'tractor' => TractorResource::make($this->whenLoaded('tractor')),
        ];
    }
}
