<?php

namespace App\Http\Resources;

use App\Support\Documents;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EquipmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $mine = $request->user()?->id === $this->user_id;

        return [
            'id' => $this->id,
            'name' => $this->name,
            // A company's tractor I'm assigned to drive is not mine: no edit,
            // and `owner` names the company (Şirkət operatorları).
            'is_mine' => $mine,
            'owner' => $this->when(! $mine && $this->relationLoaded('user') && $this->user, fn () => [
                'id' => $this->user->id,
                'name' => $this->user->companyName(),
            ]),
            // The owner's view: who may drive it.
            'operators' => $this->when($mine && $this->relationLoaded('operators'), fn () => $this->operators
                ->sortBy('name')->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->values()),
            'serial_number' => $this->serial_number,
            // Equipment type: a rental category, or a free-text "Other" label.
            'category_id' => $this->category_id,
            'type_other' => $this->type_other,
            'type_slug' => $this->category?->slug ?? 'other',
            'type_name' => $this->category?->name ?? ($this->type_other ?: 'Other'),
            'category' => CategoryResource::make($this->whenLoaded('category')),
            // Service functions this machine can perform.
            'functions' => CategoryResource::collection($this->whenLoaded('functions')),
            'function_ids' => $this->whenLoaded('functions', fn () => $this->functions->pluck('id')->values()),
            // Per-work rate and pace (tractors).
            'services' => $this->whenLoaded('functions', fn () => $this->functions->map(fn ($f) => [
                'category_id' => $f->id,
                'slug' => $f->slug,
                'name' => $f->name,
                'price_per_ha' => $f->pivot?->price_per_ha !== null ? (float) $f->pivot->price_per_ha : null,
                'ha_per_day' => $f->pivot?->ha_per_day !== null ? (float) $f->pivot->ha_per_day : null,
            ])->values()),
            // Tractor details.
            'make' => $this->make,
            'model' => $this->model,
            'year' => $this->year,
            'horsepower' => $this->horsepower,
            'plate_number' => $this->plate_number,
            'photos' => array_values((array) ($this->photos ?? [])),
            'base_lat' => $this->base_lat !== null ? (float) $this->base_lat : null,
            'base_lng' => $this->base_lng !== null ? (float) $this->base_lng : null,
            'service_radius_km' => $this->service_radius_km,
            'ha_per_day' => $this->ha_per_day !== null ? (float) $this->ha_per_day : null,
            // GPS tracking – "coming_soon" until per-OEM telematics is wired.
            'tracking_status' => $this->tracking_status,
            'last_lat' => $this->last_lat !== null ? (float) $this->last_lat : null,
            'last_lng' => $this->last_lng !== null ? (float) $this->last_lng : null,
            'last_location_at' => $this->last_location_at?->toIso8601String(),
            'is_active' => $this->is_active,
            // The admin's check (tractors only; other types are approved).
            // pending | approved | rejected, with the reason on a rejection.
            'has_texpasport' => Documents::exists($this->texpasport_path),
            'has_texpasport_back' => Documents::exists($this->texpasport_back_path),
            'approval_status' => $this->approval_status,
            'approval_reason' => $this->approval_reason,
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
