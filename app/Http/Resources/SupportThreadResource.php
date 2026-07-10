<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupportThreadResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user' => UserResource::make($this->whenLoaded('user')),
            'status' => $this->status,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'rating' => $this->rating,
            'feedback' => $this->feedback,
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'unread_count' => (int) ($this->unread_count ?? 0),
            'latest_message' => SupportMessageResource::make($this->whenLoaded('latestMessage')),
            'messages' => SupportMessageResource::collection($this->whenLoaded('messages')),
        ];
    }
}
