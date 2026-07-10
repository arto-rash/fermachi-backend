<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'avatar_url' => $this->avatar_url,
            'roles' => $this->getRoleNames(),
            'country' => $this->country,
            'region' => $this->region,
            'locale' => $this->locale,
            'home_lat' => $this->home_lat,
            'home_lng' => $this->home_lng,
            'email_verified' => $this->hasVerifiedEmail(),
            'rating_avg' => (float) $this->rating_avg,
            'rating_count' => $this->rating_count,
            'is_active' => $this->is_active,
            // AI subscription state — only for the user themselves (e.g. /me), so
            // the monthly-count query and quota never run for embedded other users.
            'ai_premium_active' => $this->when(
                $request->user()?->id === $this->id,
                fn () => $this->hasActiveAiSubscription(),
            ),
            'ai_free_remaining' => $this->when(
                $request->user()?->id === $this->id,
                fn () => $this->aiFreeRemaining(),
            ),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
