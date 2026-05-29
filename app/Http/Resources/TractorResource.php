<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TractorResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'make' => $this->make,
            'model' => $this->model,
            'year' => $this->year,
            'horsepower' => $this->horsepower,
            'registration_number' => $this->registration_number,
            'status' => $this->status?->value,
            'rates' => [
                'hourly' => $this->hourly_rate !== null ? (float) $this->hourly_rate : null,
                'daily' => $this->daily_rate !== null ? (float) $this->daily_rate : null,
                'per_hectare' => $this->per_hectare_rate !== null ? (float) $this->per_hectare_rate : null,
            ],
            'location' => [
                'lat' => $this->current_lat !== null ? (float) $this->current_lat : null,
                'lng' => $this->current_lng !== null ? (float) $this->current_lng : null,
                'service_radius_km' => (float) $this->service_radius_km,
            ],
            'distance_km' => isset($this->distance_km) ? round((float) $this->distance_km, 2) : null,
            'rating_avg' => (float) $this->rating_avg,
            'rating_count' => $this->rating_count,
            'photo_url' => $this->photo_url,
            'description' => $this->description,
            'owner' => UserResource::make($this->whenLoaded('owner')),
            'operator' => UserResource::make($this->whenLoaded('operator')),
            'implements' => ImplementResource::collection($this->whenLoaded('implements')),
            'services' => ServiceResource::collection($this->whenLoaded('services')),
        ];
    }
}
