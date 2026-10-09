<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApprovalState;
use App\Enums\ListingType;
use App\Http\Controllers\Controller;
use App\Http\Resources\OperatorProfileResource;
use App\Http\Resources\TractorServiceResource;
use App\Http\Resources\UserResource;
use App\Models\Category;
use App\Models\TractorService;
use App\Rules\Voen;
use App\Support\TractorPlanning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * @group Tractor jobs
 *
 * The tractor side's reference data and account setup: the works with their
 * reference prices, an owner's company, an operator's profile. Owners and
 * operators wait for an admin's approval after submitting (FLOWS.md
 * "Traktor işi").
 */
class TractorAccountController extends Controller
{
    /** The tractor works with reference economics, plus platform terms. */
    public function services(): JsonResponse
    {
        $services = TractorService::query()->active()->with('category.parent')->orderBy('sort_order')->get();

        return response()->json([
            'data' => TractorServiceResource::collection($services),
            'fuel_price_per_l' => TractorService::fuelPrice(),
            'commission_rate' => (float) config('marketplace.tractor.commission_rate'),
            'enabled' => (bool) config('marketplace.tractor.enabled'),
        ]);
    }

    /**
     * Become (or update) a Texnika sahibi: the company behind the fleet.
     * Reuses the seller profile's business identity; a VÖEN is required.
     */
    public function submitOwner(Request $request): UserResource
    {
        $data = $request->validate([
            'business_name' => ['required', 'string', 'max:160'],
            'voen' => ['required', new Voen],
        ]);
        $user = $request->user();

        DB::transaction(function () use ($user, $data) {
            $user->sellerProfile()->updateOrCreate([], $data);
            $user->forceFill([
                'is_tractor_owner' => true,
                // Re-submitting after a rejection goes back for review; an
                // approved owner editing their details stays approved.
                'owner_status' => $user->owner_status === ApprovalState::Approved ? ApprovalState::Approved : ApprovalState::Pending,
                'owner_rejection_reason' => null,
            ])->save();
        });

        return UserResource::make($user->fresh()->load('sellerProfile.categories'));
    }

    public function showOperator(Request $request): JsonResponse
    {
        $profile = $request->user()->operatorProfile()->with('machineTypes')->first();

        return response()->json(['data' => $profile ? OperatorProfileResource::make($profile) : null]);
    }

    /**
     * Become (or update) an Operator. A licence photo is what the admin checks.
     */
    public function saveOperator(Request $request): JsonResponse
    {
        $data = $request->validate([
            'experience_years' => ['nullable', 'integer', 'between:0,60'],
            'licence_number' => ['nullable', 'string', 'max:64'],
            'licence_photo_url' => ['required', 'string', 'max:2048'],
            'bio' => ['nullable', 'string', 'max:1000'],
            'home_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'home_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'integer', 'between:1,500'],
            'is_available' => ['sometimes', 'boolean'],
            'min_rate_per_ha' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'machine_type_ids' => ['required', 'array', 'min:1'],
            'machine_type_ids.*' => ['integer', 'exists:categories,id'],
        ]);
        $user = $request->user();
        // Where they start from: the account's home unless they set another
        // (matching needs one; the forms don't ask twice).
        if (! array_key_exists('home_lat', $data) && $user->operatorProfile?->home_lat === null && $user->home_lat !== null) {
            $data['home_lat'] = $user->home_lat;
            $data['home_lng'] = $user->home_lng;
        }

        $profile = DB::transaction(function () use ($user, $data) {
            $profile = $user->operatorProfile()->updateOrCreate([], collect($data)->except('machine_type_ids')->all());
            // Only machine types (rental categories) count.
            $profile->machineTypes()->sync(
                Category::whereIn('id', $data['machine_type_ids'])->where('type', ListingType::Rental->value)->pluck('id')
            );
            $user->forceFill([
                'is_operator' => true,
                'operator_status' => $user->operator_status === ApprovalState::Approved ? ApprovalState::Approved : ApprovalState::Pending,
                'operator_rejection_reason' => null,
            ])->save();

            return $profile;
        });

        return response()->json([
            'data' => OperatorProfileResource::make($profile->load('machineTypes')),
            'user' => UserResource::make($user->fresh()),
        ]);
    }

    /**
     * The owner's planning view (FLOWS.md "Traktor işi" → Planning): demand
     * near their tractors per work and month, how full each tractor is, and
     * the per-hectare economics.
     */
    public function planning(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isApprovedOwner(), 403, __('messages.owner_not_approved'));
        $now = (int) now('Asia/Baku')->year;
        $data = $request->validate(['year' => ['nullable', 'integer', 'between:'.($now - 1).','.($now + 1)]]);

        return response()->json(['data' => (new TractorPlanning($user, (int) ($data['year'] ?? $now)))->build()]);
    }
}
