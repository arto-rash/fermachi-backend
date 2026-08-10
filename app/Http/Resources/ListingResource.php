<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ListingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type?->value,
            'category_id' => $this->category_id,
            'category' => CategoryResource::make($this->whenLoaded('category')),
            // Root-to-leaf chain ("Gübrə › Kaliumlu gübrələr › Kalium sulfat")
            // with ids + slugs, so clients render the breadcrumb, localize each
            // segment by slug and link each level to a filtered marketplace.
            // Eager-load category.parent.parent or this costs queries.
            'category_path' => $this->whenLoaded('category', fn () => $this->category->pathNodes()),
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status?->value,
            'price' => $this->price !== null ? (float) $this->price : null,
            'price_unit' => $this->price_unit?->value,
            'currency' => $this->currency,
            'unit' => $this->unit,
            'quantity_available' => $this->quantity_available !== null ? (float) $this->quantity_available : null,
            'location' => [
                'lat' => $this->current_lat !== null ? (float) $this->current_lat : null,
                'lng' => $this->current_lng !== null ? (float) $this->current_lng : null,
                'service_radius_km' => $this->service_radius_km !== null ? (float) $this->service_radius_km : null,
            ],
            'distance_km' => isset($this->distance_km) ? round((float) $this->distance_km, 2) : null,
            'attributes' => $this->resource->getAttribute('attributes') ?? [],
            'rating_avg' => (float) $this->rating_avg,
            'rating_count' => $this->rating_count,
            'photo_url' => $this->photo_url,
            // Always an array for clients (falls back to the legacy single photo).
            'photos' => ! empty($this->photos)
                ? array_values($this->photos)
                : ($this->photo_url ? [$this->photo_url] : []),
            // Optional short product video (hosted URL), one per listing.
            'video_url' => $this->video_url,
            'approval_status' => $this->approval_status?->value,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            // Null for every live listing. Only the admin review route resolves
            // trashed rows, and it needs to tell the admin the submission was
            // withdrawn rather than present it as still moderatable.
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'is_premium' => $this->isPremium(),
            'premium_until' => $this->premium_until?->toIso8601String(),
            // Where the listing came from. `is_external` is the flag clients
            // branch on: an external card links out instead of offering to
            // book, and has no Fermachi provider behind it.
            'source' => $this->source?->value,
            'is_external' => $this->isExternal(),
            'external_url' => $this->external_url,
            'external_store_name' => $this->external_store_name,
            'provider' => UserResource::make($this->whenLoaded('provider')),
        ];
    }
}
