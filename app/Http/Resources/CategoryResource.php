<?php

namespace App\Http\Resources;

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
            // Nested subtree, present when the index eager-loads it.
            'children' => CategoryResource::collection($this->whenLoaded('children')),
        ];
    }
}
