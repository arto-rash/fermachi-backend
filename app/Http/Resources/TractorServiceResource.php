<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One tractor work and its reference economics per hectare. */
class TractorServiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'slug' => $this->category?->slug,
            'name' => $this->category?->name,
            'parent_slug' => $this->category?->parent?->slug,
            'reference_price_per_ha' => (float) $this->reference_price_per_ha,
            'fuel_l_per_ha' => (float) $this->fuel_l_per_ha,
            'operator_rate_per_ha' => $this->operator_rate_per_ha !== null ? (float) $this->operator_rate_per_ha : null,
            'icon' => $this->icon,
            'sort_order' => $this->sort_order,
            'is_active' => (bool) $this->is_active,
        ];
    }
}
