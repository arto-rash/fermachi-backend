<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An invite to drive a tractor job. The job travels as a short summary (work,
 * area, days, place, tractor): no contacts until the operator accepts.
 */
class OperatorInviteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $job = $this->booking;
        $ha = (float) $job->estimated_hectares;

        return [
            'id' => $this->id,
            'booking_id' => $this->booking_id,
            'status' => $this->isLive() || $this->status !== 'pending' ? $this->status : 'expired',
            'rate_per_ha' => (float) $this->rate_per_ha,
            'total_pay' => round($ha * (float) $this->rate_per_ha, 2),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'responded_at' => $this->responded_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'distance_km' => $this->distance_km ?? null,
            'owner' => self::person($this->relationLoaded('owner') ? $this->owner : null),
            'operator' => self::person($this->relationLoaded('operator') ? $this->operator : null),
            'job' => [
                'id' => $job->id,
                'reference' => $job->reference,
                'category' => $job->relationLoaded('category') && $job->category
                    ? ['id' => $job->category->id, 'slug' => $job->category->slug, 'name' => $job->category->name]
                    : null,
                'hectares' => $ha,
                'start_date' => $job->start_date?->toDateString(),
                'end_date' => $job->end_date?->toDateString(),
                'place' => $job->relationLoaded('farm') && $job->farm ? ($job->farm->region ?: $job->farm->name) : $job->location_address,
                'location' => ['lat' => $job->location_lat !== null ? (float) $job->location_lat : null, 'lng' => $job->location_lng !== null ? (float) $job->location_lng : null],
                'tractor' => $job->relationLoaded('equipment') && $job->equipment
                    ? ['id' => $job->equipment->id, 'name' => $job->equipment->name, 'make' => $job->equipment->make, 'model' => $job->equipment->model, 'horsepower' => $job->equipment->horsepower]
                    : null,
            ],
        ];
    }

    /** @return array<string, mixed>|null */
    public static function person(mixed $u): ?array
    {
        if (! $u) {
            return null;
        }

        return [
            'id' => $u->id,
            'name' => $u->name,
            'avatar_url' => $u->avatar_url,
            'rating_avg' => (float) $u->rating_avg,
            'rating_count' => (int) $u->rating_count,
        ];
    }
}
