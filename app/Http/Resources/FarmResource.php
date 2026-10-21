<?php

namespace App\Http\Resources;

use App\Support\Cities;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FarmResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'address' => $this->address,
            'region' => $this->region,
            'region_label' => Cities::name($this->region) ?? $this->region,
            'country' => $this->country,
            'latitude' => (float) $this->latitude,
            'longitude' => (float) $this->longitude,
            'size_hectares' => $this->size_hectares !== null ? (float) $this->size_hectares : null,
            'boundary' => $this->resource->getAttribute('boundary'),
            'primary_crop' => $this->primary_crop,
            'soil_type' => $this->soil_type,
            'notes' => $this->notes,
            'sectors' => SectorResource::collection($this->whenLoaded('sectors')),
            'owner' => UserResource::make($this->whenLoaded('owner')),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
