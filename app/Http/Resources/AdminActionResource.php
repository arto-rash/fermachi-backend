<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One admin action log row. Clients build the sentence from `action` + `meta`. */
class AdminActionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'action' => $this->action?->value,
            'actor' => $this->whenLoaded('actor', fn () => $this->actor ? [
                'id' => $this->actor->id,
                'name' => $this->actor->name,
                'avatar_url' => $this->actor->avatar_url,
            ] : null),
            'subject' => [
                'type' => $this->subject_type,
                'id' => $this->subject_id,
                'label' => $this->meta['label'] ?? null,
            ],
            'meta' => (object) array_diff_key($this->meta ?? [], ['label' => true]),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
