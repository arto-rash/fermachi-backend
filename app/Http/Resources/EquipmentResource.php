<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EquipmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'serial_number' => $this->serial_number,
            // Equipment type: a rental category, or a free-text "Other" label.
            'category_id' => $this->category_id,
            'type_other' => $this->type_other,
            'type_slug' => $this->category?->slug ?? 'other',
            'type_name' => $this->category?->name ?? ($this->type_other ?: 'Other'),
            'category' => CategoryResource::make($this->whenLoaded('category')),
            // Service functions this machine can perform.
            'functions' => CategoryResource::collection($this->whenLoaded('functions')),
            'function_ids' => $this->whenLoaded('functions', fn () => $this->functions->pluck('id')->values()),
            // GPS tracking — "coming_soon" until per-OEM telematics is wired.
            'tracking_status' => $this->tracking_status,
            'last_lat' => $this->last_lat !== null ? (float) $this->last_lat : null,
            'last_lng' => $this->last_lng !== null ? (float) $this->last_lng : null,
            'last_location_at' => $this->last_location_at?->toIso8601String(),
            'is_active' => $this->is_active,
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
