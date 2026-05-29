<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'booking_id' => $this->booking_id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'direction' => $this->direction,
            'reviewer' => UserResource::make($this->whenLoaded('reviewer')),
            'reviewee' => UserResource::make($this->whenLoaded('reviewee')),
            'tractor_id' => $this->tractor_id,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
