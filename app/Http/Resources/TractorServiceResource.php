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
            'parent_name' => $this->category?->parent?->name,
            'reference_price_per_ha' => (float) $this->reference_price_per_ha,
            'fuel_l_per_ha' => (float) $this->fuel_l_per_ha,
            'operator_rate_per_ha' => $this->operator_rate_per_ha !== null ? (float) $this->operator_rate_per_ha : null,
            'icon' => $this->icon,
            // Admin-uploaded photo; null means the apps use their bundled one.
            'image_url' => $this->image_url,
            // Months 1–12 the work is in season, and whether this one is.
            'season_months' => array_values($this->season_months ?? []),
            'in_season' => in_array((int) now('Asia/Baku')->month, $this->season_months ?? [], true),
            // Tractor jobs posted for it lately: the home row's fallback order
            // when nothing is in season. Only on the public catalogue.
            'orders_last_90d' => $this->when(isset($this->orders_last_90d), fn () => (int) $this->orders_last_90d),
            'sort_order' => $this->sort_order,
            'is_active' => (bool) $this->is_active,
        ];
    }
}
