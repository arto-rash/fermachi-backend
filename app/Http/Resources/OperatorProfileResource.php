<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** An operator's working profile. */
class OperatorProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'experience_years' => $this->experience_years,
            'licence_number' => $this->licence_number,
            'licence_photo_url' => $this->licence_photo_url,
            // The private licence upload is never linked here; admins open it
            // through a short-lived link.
            'has_licence_document' => filled($this->licence_document_path),
            'bio' => $this->bio,
            'home_lat' => $this->home_lat !== null ? (float) $this->home_lat : null,
            'home_lng' => $this->home_lng !== null ? (float) $this->home_lng : null,
            'radius_km' => $this->radius_km,
            'is_available' => (bool) $this->is_available,
            'min_rate_per_ha' => $this->min_rate_per_ha !== null ? (float) $this->min_rate_per_ha : null,
            'machine_type_ids' => $this->whenLoaded('machineTypes', fn () => $this->machineTypes->pluck('id')->values()),
            'machine_types' => CategoryResource::collection($this->whenLoaded('machineTypes')),
        ];
    }
}
