<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ServiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'billing_unit' => $this->billing_unit,
            'suggested_rate' => $this->suggested_rate !== null ? (float) $this->suggested_rate : null,
            'icon' => $this->icon,
            'is_active' => $this->is_active,
        ];
    }
}
