<?php

namespace App\Http\Resources;

use App\Support\Cities;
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
            'region_label' => Cities::name($this->region) ?? $this->region,
            'locale' => $this->locale,
            'home_lat' => $this->home_lat,
            'home_lng' => $this->home_lng,
            'phone_verified' => $this->hasVerifiedPhone(),
            // Identity proven with SIMA; the auction section requires it.
            'sima_verified' => $this->hasSimaIdentity(),
            'sima_name' => $this->when($request->user()?->id === $this->id, fn () => $this->sima_name),
            'rating_avg' => (float) $this->rating_avg,
            'rating_count' => $this->rating_count,
            'is_active' => $this->is_active,
            // How the member self-identifies + whether they may sell goods yet
            // (a VÖEN on the seller profile is the gate).
            'is_farmer' => (bool) $this->is_farmer,
            'is_seller' => (bool) $this->is_seller,
            // Tractor side (FLOWS.md "Traktor işi"): owner and operator need an
            // admin's approval, so each carries its review state.
            'is_tractor_owner' => (bool) $this->is_tractor_owner,
            'is_operator' => (bool) $this->is_operator,
            'owner_status' => $this->owner_status?->value ?? 'none',
            'operator_status' => $this->operator_status?->value ?? 'none',
            // Late withdrawals from tractor jobs, for admins.
            'tractor_strikes' => $this->when($request->user()?->isAdmin() ?? false, fn () => (int) $this->tractor_strikes),
            'owner_rejection_reason' => $this->when($request->user()?->id === $this->id || $request->user()?->isAdmin(), fn () => $this->owner_rejection_reason),
            'operator_rejection_reason' => $this->when($request->user()?->id === $this->id || $request->user()?->isAdmin(), fn () => $this->operator_rejection_reason),
            'can_sell_goods' => $this->canSellGoods(),
            // The supplier's business identity, only where eager-loaded.
            'seller_profile' => $this->whenLoaded('sellerProfile', fn () => $this->sellerProfile ? [
                'business_name' => $this->sellerProfile->business_name,
                'voen' => $this->sellerProfile->voen,
                'has_voen' => filled($this->sellerProfile->voen),
                'categories' => $this->sellerProfile->relationLoaded('categories')
                    ? $this->sellerProfile->categories->map(fn ($c) => [
                        'id' => $c->id,
                        'slug' => $c->slug,
                        'name' => $c->name,
                        'icon' => $c->icon,
                    ])->values()
                    : [],
            ] : null),
            // The tractor owner's identity, for themselves and admins only.
            'owner_profile' => $this->when(
                $this->relationLoaded('ownerProfile') && ($request->user()?->id === $this->id || $request->user()?->isAdmin()),
                fn () => $this->ownerProfile ? [
                    'kind' => $this->ownerProfile->kind,
                    'business_name' => $this->ownerProfile->business_name,
                    'voen' => $this->ownerProfile->voen,
                    'fin' => $this->ownerProfile->maskedFin(),
                    'has_id_document' => filled($this->ownerProfile->id_document_path),
                    'drives_self' => (bool) $this->ownerProfile->drives_self,
                ] : null,
            ),
            // Distinct farming sectors across the user's farms (admin views eager
            // -load `farms.sectors`; absent everywhere else so it stays cheap).
            'sectors' => $this->whenLoaded('farms', fn () => $this->farms
                ->flatMap->sectors
                ->unique('id')
                ->map(fn ($s) => ['slug' => $s->slug, 'name' => $s->name, 'icon' => $s->icon])
                ->values()),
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
            // Set only for soft-deleted accounts (admin views them via withTrashed).
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
