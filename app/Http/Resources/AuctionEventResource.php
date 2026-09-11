<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A sale as the catalogue shows it: what it is, where the machines stand,
 * when the room opens and how long is left on the countdown.
 */
class AuctionEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $e = $this->resource;

        return [
            'id' => $e->id,
            'slug' => $e->slug,
            'title' => $e->title,
            'description' => $e->description,
            'location' => $e->location,
            'lat' => $e->lat !== null ? (float) $e->lat : null,
            'lng' => $e->lng !== null ? (float) $e->lng : null,
            'photo_url' => $e->photo_url,
            'status' => $e->status?->value,
            'starts_at' => $e->starts_at?->toIso8601String(),
            'ends_at' => $e->ends_at?->toIso8601String(),
            'seconds_until_start' => $e->secondsUntilStart(),
            'seconds_until_end' => $e->secondsUntilEnd(),
            'lot_interval_seconds' => $e->lot_interval_seconds,
            'inspection_note' => $e->inspection_note,
            // Set by withCount on the listing queries.
            'lot_count' => $e->auctions_count ?? null,
            'lots' => AuctionResource::collection($this->whenLoaded('auctions')),
            'server_time' => now()->toIso8601String(),
        ];
    }
}
