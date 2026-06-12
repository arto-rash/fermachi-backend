<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'booking_id' => $this->booking_id,
            'subject' => $this->subject,
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            // Present on the list endpoint (computed via withCount); 0 elsewhere.
            'unread_count' => (int) ($this->unread_count ?? 0),
            'participants' => UserResource::collection($this->whenLoaded('participants')),
            'messages' => MessageResource::collection($this->whenLoaded('messages')),
        ];
    }
}
