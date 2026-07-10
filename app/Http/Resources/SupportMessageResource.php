<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SupportMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'support_thread_id' => $this->support_thread_id,
            'sender' => UserResource::make($this->whenLoaded('sender')),
            'sender_id' => $this->sender_id,
            'body' => $this->body,
            'attachment_url' => $this->attachment_url,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
