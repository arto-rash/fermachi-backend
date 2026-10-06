<?php

namespace App\Http\Resources;

use App\Support\Cities;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ListingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type?->value,
            // fixed | auction. An auction lot carries a summary of its current
            // run (when eager-loaded) so cards can show the bid + countdown.
            'sale_mode' => $this->sale_mode?->value ?? 'fixed',
            // reparable | parts | scrap: three different markets, said up front.
            'lot_grade' => $this->lot_grade?->value,
            'auction' => $this->whenLoaded('latestAuction', fn () => $this->latestAuction ? [
                'id' => $this->latestAuction->id,
                'status' => $this->latestAuction->status?->value,
                'starting_price' => (float) $this->latestAuction->starting_price,
                'current_price' => $this->latestAuction->current_price !== null ? (float) $this->latestAuction->current_price : null,
                'min_next_bid' => $this->latestAuction->minNextBid(),
                'buy_now_price' => $this->latestAuction->buy_now_price !== null ? (float) $this->latestAuction->buy_now_price : null,
                'can_buy_now' => $this->latestAuction->canBuyNow(),
                'bid_count' => $this->latestAuction->bid_count,
                'ends_at' => $this->latestAuction->ends_at?->toIso8601String(),
                'reserve_met' => $this->latestAuction->hasReserve() ? $this->latestAuction->reserveMet() : null,
                'has_reserve' => $this->latestAuction->hasReserve(),
                'duration_days' => $this->latestAuction->duration_days,
                'scheduled_start_at' => $this->latestAuction->scheduled_start_at?->toIso8601String(),
                // The reserve itself is only ever shown to the seller or an admin.
                'reserve_price' => $this->when(
                    ($u = $request->user('sanctum')) !== null && ($u->id === $this->provider_id || $u->isAdmin()),
                    fn () => $this->latestAuction->reserve_price !== null ? (float) $this->latestAuction->reserve_price : null,
                ),
                'run_no' => $this->when(
                    ($u2 = $request->user('sanctum')) !== null && ($u2->id === $this->provider_id || $u2->isAdmin()),
                    fn () => $this->latestAuction->run_no,
                ),
            ] : null),
            // How many times this lot has been to auction, and how many it may
            // be. Seller and admin only, like the reserve above.
            'auction_runs_used' => $this->when(
                ($u3 = $request->user('sanctum')) !== null && ($u3->id === $this->provider_id || $u3->isAdmin()),
                fn () => (int) $this->auction_runs_used,
            ),
            'auction_runs_allowed' => $this->when(
                ($u4 = $request->user('sanctum')) !== null && ($u4->id === $this->provider_id || $u4->isAdmin()),
                fn () => $this->auctionRunsAllowed(),
            ),
            'category_id' => $this->category_id,
            'category' => CategoryResource::make($this->whenLoaded('category')),
            // Root-to-leaf chain ("Gübrə › Kaliumlu gübrələr › Kalium sulfat")
            // with ids + slugs, so clients render the breadcrumb, localize each
            // segment by slug and link each level to a filtered marketplace.
            // Eager-load category.parent.parent or this costs queries.
            'category_path' => $this->whenLoaded('category', fn () => $this->category->pathNodes()),
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status?->value,
            'price' => $this->price !== null ? (float) $this->price : null,
            'price_unit' => $this->price_unit?->value,
            'currency' => $this->currency,
            'unit' => $this->unit,
            'quantity_available' => $this->quantity_available !== null ? (float) $this->quantity_available : null,
            'location' => [
                // Slug + name in the caller's locale; null for an unplaced listing.
                'city' => $this->city,
                'city_name' => Cities::name($this->city),
                'lat' => $this->current_lat !== null ? (float) $this->current_lat : null,
                'lng' => $this->current_lng !== null ? (float) $this->current_lng : null,
                'service_radius_km' => $this->service_radius_km !== null ? (float) $this->service_radius_km : null,
            ],
            'distance_km' => isset($this->distance_km) ? round((float) $this->distance_km, 2) : null,
            'attributes' => $this->resource->getAttribute('attributes') ?? [],
            'rating_avg' => (float) $this->rating_avg,
            'rating_count' => $this->rating_count,
            'photo_url' => $this->photo_url,
            // Always an array for clients (falls back to the legacy single photo).
            'photos' => ! empty($this->photos)
                ? array_values($this->photos)
                : ($this->photo_url ? [$this->photo_url] : []),
            // The uncropped source behind each photo, parallel to `photos`, so
            // an editor can reopen a crop and widen it instead of cropping the
            // crop. Empty when nothing has been re-framed.
            'photos_original' => array_values((array) ($this->photos_original ?? [])),
            // Optional short product video (hosted URL), one per listing.
            'video_url' => $this->video_url,
            'approval_status' => $this->approval_status?->value,
            'approved_at' => $this->approved_at?->toIso8601String(),
            // When it last went to the moderation queue (the queue's order).
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            // Admin review only: the neighbours in the pending queue.
            'queue' => $this->when($this->moderation_queue !== null, fn () => $this->moderation_queue),
            'rejection_reason' => $this->rejection_reason,
            // Null for every live listing. Only the admin review route resolves
            // trashed rows, and it needs to tell the admin the submission was
            // withdrawn rather than present it as still moderatable.
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'is_premium' => $this->isPremium(),
            'premium_until' => $this->premium_until?->toIso8601String(),
            // Where the listing came from. `is_external` is the flag clients
            // branch on: an external card links out instead of offering to
            // book, and has no Fermachi provider behind it.
            'source' => $this->source?->value,
            'is_external' => $this->isExternal(),
            'external_url' => $this->external_url,
            'external_store_name' => $this->external_store_name,
            'provider' => UserResource::make($this->whenLoaded('provider')),
        ];
    }
}
