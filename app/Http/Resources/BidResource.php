<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A history row. The bidder is only ever an alias number; `is_me` is for the viewer. */
class BidResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $viewer = $request->user('sanctum');

        return [
            'id' => $this->id,
            'alias_no' => $this->alias_no,
            'amount' => (float) $this->amount,
            'kind' => $this->kind?->value,
            'created_at' => $this->created_at?->toIso8601String(),
            'is_me' => $viewer !== null && $viewer->id === $this->bidder_id,
        ];
    }
}
