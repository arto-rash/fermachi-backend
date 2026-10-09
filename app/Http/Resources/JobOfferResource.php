<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** An owner's offer on a tractor job. */
class JobOfferResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $job = $this->relationLoaded('booking') ? $this->booking : null;
        $e = $this->relationLoaded('equipment') ? $this->equipment : null;

        return [
            'id' => $this->id,
            'booking_id' => $this->booking_id,
            'status' => $this->status,
            'price_per_ha' => (float) $this->price_per_ha,
            'start_date' => $this->start_date?->toDateString(),
            'end_date' => $this->end_date?->toDateString(),
            'self_operated' => (bool) $this->self_operated,
            'note' => $this->note,
            'total_price' => $job ? $this->totalFor($job) : null,
            'outside_range' => $job ? $this->outsideRange($job) : false,
            'provider' => UserResource::make($this->whenLoaded('provider')),
            'equipment' => $e ? [
                'id' => $e->id,
                'name' => $e->name,
                'make' => $e->make,
                'model' => $e->model,
                'year' => $e->year,
                'horsepower' => $e->horsepower,
                'photos' => array_values((array) ($e->photos ?? [])),
            ] : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
