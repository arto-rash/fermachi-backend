<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApprovalState;
use App\Enums\BookingKind;
use App\Enums\ListingType;
use App\Http\Controllers\Controller;
use App\Http\Resources\OperatorProfileResource;
use App\Http\Resources\TractorServiceResource;
use App\Http\Resources\UserResource;
use App\Models\Booking;
use App\Models\Category;
use App\Models\OwnerProfile;
use App\Models\TractorService;
use App\Rules\Fin;
use App\Rules\Voen;
use App\Support\Documents;
use App\Support\TractorPlanning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
        // One grouped count for the whole catalogue (the home season row).
        $recent = Booking::query()
            ->where('kind', BookingKind::TractorJob->value)
            ->where('created_at', '>=', now()->subDays(90))
            ->whereIn('category_id', $services->pluck('category_id'))
            ->groupBy('category_id')
            ->selectRaw('category_id, count(*) as n')
            ->pluck('n', 'category_id');
        $services->each(fn (TractorService $s) => $s->setAttribute('orders_last_90d', (int) ($recent[$s->category_id] ?? 0)));

        return response()->json([
            'data' => TractorServiceResource::collection($services),
            'fuel_price_per_l' => TractorService::fuelPrice(),
            'commission_rate' => (float) config('marketplace.tractor.commission_rate'),
            'enabled' => (bool) config('marketplace.tractor.enabled'),
        ]);
    }

    /**
     * Become (or update) a tractor owner ("Traktorum var"). Who stands behind
     * the account is a company (name + VÖEN) or a person (FIN + ID card). An
     * owner who drives their own tractor sends the licence on the same form:
     * that fills their operator side too, and one review covers both.
     */
    public function submitOwner(Request $request): UserResource
    {
        $user = $request->user();
        $docs = 'starts_with:'.Documents::prefixFor($user);
        $data = $request->validate([
            'kind' => ['required', Rule::in([OwnerProfile::COMPANY, OwnerProfile::PERSON])],
            'business_name' => ['required_if:kind,company', 'nullable', 'string', 'max:160'],
            'voen' => ['required_if:kind,company', 'nullable', new Voen],
            'fin' => ['required_if:kind,person', 'nullable', new Fin],
            'id_document' => ['nullable', 'string', 'max:512', $docs],
            'drives_self' => ['required', 'boolean'],
            'licence_document' => ['nullable', 'string', 'max:512', $docs],
            'licence_number' => ['nullable', 'string', 'max:64'],
        ]);
        $person = $data['kind'] === OwnerProfile::PERSON;
        $existing = $user->ownerProfile;
        // A person's ID card (and a driver's licence) can't be skipped; on an
        // edit the one already on file counts.
        if ($person && empty($data['id_document']) && ! $existing?->id_document_path) {
            throw ValidationException::withMessages(['id_document' => __('messages.id_document_required')]);
        }
        $licence = $data['licence_document'] ?? null;
        if ($data['drives_self'] && ! $licence && ! $user->operatorProfile?->licence_document_path && ! $user->operatorProfile?->licence_photo_url) {
            throw ValidationException::withMessages(['licence_document' => __('messages.licence_required')]);
        }
        $licenceNumber = trim((string) ($data['licence_number'] ?? '')) ?: null;
        if ($data['drives_self'] && ! $licenceNumber && ! $user->operatorProfile?->licence_number) {
            throw ValidationException::withMessages(['licence_number' => __('messages.licence_number_required')]);
        }

        DB::transaction(function () use ($user, $data, $person, $licence, $licenceNumber) {
            $user->ownerProfile()->updateOrCreate([], [
                'kind' => $data['kind'],
                'business_name' => $person ? null : $data['business_name'],
                'voen' => $person ? null : $data['voen'],
                'fin' => $person ? strtoupper(trim($data['fin'])) : null,
                'id_document_path' => $person ? ($data['id_document'] ?? $user->ownerProfile?->id_document_path) : null,
                'drives_self' => $data['drives_self'],
            ]);
            $user->forceFill([
                'is_tractor_owner' => true,
                // Re-submitting after a rejection goes back for review; an
                // approved owner editing their details stays approved.
                'owner_status' => self::nextStatus($user->owner_status),
                'owner_rejection_reason' => null,
            ]);

            if ($data['drives_self']) {
                // They drive their own tractor: the operator side comes along,
                // with tractors as the machine type and the account's home.
                $profile = $user->operatorProfile()->updateOrCreate([], array_filter([
                    'licence_document_path' => $licence,
                    'licence_number' => $licenceNumber,
                    'home_lat' => $user->operatorProfile?->home_lat ?? $user->home_lat,
                    'home_lng' => $user->operatorProfile?->home_lng ?? $user->home_lng,
                ], fn ($v) => $v !== null));
                $tractor = Category::where('slug', 'tractor')->value('id');
                if ($tractor) {
                    $profile->machineTypes()->syncWithoutDetaching([$tractor]);
                }
                $user->forceFill([
                    'is_operator' => true,
                    'operator_status' => self::nextStatus($user->operator_status),
                    'operator_rejection_reason' => null,
                ]);
            }
            $user->save();
        });

        return UserResource::make($user->fresh()->load(['sellerProfile.categories', 'ownerProfile']));
    }

    /** Approved stays approved on an edit; anything else goes (back) for review. */
    private static function nextStatus(?ApprovalState $current): ApprovalState
    {
        return $current === ApprovalState::Approved ? ApprovalState::Approved : ApprovalState::Pending;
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
            // Ops can't approve without it, and it was always skipped.
            'licence_number' => ['required', 'string', 'max:64'],
            // New uploads go to the private disk; older profiles kept a URL.
            'licence_document' => ['nullable', 'string', 'max:512', 'starts_with:'.Documents::prefixFor($request->user())],
            'licence_photo_url' => ['nullable', 'string', 'max:2048'],
            'bio' => ['nullable', 'string', 'max:1000'],
            'home_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'home_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'integer', 'between:1,500'],
            'is_available' => ['sometimes', 'boolean'],
            'min_rate_per_ha' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'machine_type_ids' => ['required', 'array', 'min:1'],
            'machine_type_ids.*' => ['integer', 'exists:categories,id'],
        ]);
        $data['licence_number'] = trim($data['licence_number']);
        $user = $request->user();
        if (empty($data['licence_document']) && empty($data['licence_photo_url'])
            && ! $user->operatorProfile?->licence_document_path && ! $user->operatorProfile?->licence_photo_url) {
            throw ValidationException::withMessages(['licence_document' => __('messages.licence_required')]);
        }
        if (! empty($data['licence_document'])) {
            $data['licence_document_path'] = $data['licence_document'];
        }
        unset($data['licence_document']);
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
                'operator_status' => self::nextStatus($user->operator_status),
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
