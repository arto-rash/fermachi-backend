<?php

namespace App\Http\Resources;

use App\Support\TractorMatching;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'type' => $this->type?->value,
            'name' => $this->name,
            'slug' => $this->slug,
            'default_price_unit' => $this->default_price_unit?->value,
            'icon' => $this->icon,
            'description' => $this->description,
            'is_active' => $this->is_active,
            // Ordered through the tractor-job flow, not as an open request.
            'tractor_work' => isset(TractorMatching::tractorFlowCategoryIds()[$this->id]),
            // Nested subtree, present when the index eager-loads it.
            'children' => CategoryResource::collection($this->whenLoaded('children')),
        ];
    }
}
