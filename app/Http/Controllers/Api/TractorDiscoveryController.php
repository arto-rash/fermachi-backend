<?php

namespace App\Http\Controllers\Api;

use App\Enums\TractorStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\TractorResource;
use App\Models\Tractor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Tractors (discovery)
 *
 * Public discovery / search of available tractors.
 */
class TractorDiscoveryController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:lat'],
            'radius_km' => ['nullable', 'numeric', 'between:1,500'],
            'service_id' => ['nullable', 'integer', 'exists:services,id'],
            'implement_id' => ['nullable', 'integer', 'exists:implements,id'],
            'min_hp' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = Tractor::query()
            ->with(['owner', 'operator', 'implements', 'services'])
            ->where('status', TractorStatus::Available->value);

        if ($request->filled('service_id')) {
            $query->whereHas('services', fn ($q) => $q->where('services.id', $request->integer('service_id')));
        }

        if ($request->filled('implement_id')) {
            $query->whereHas('implements', fn ($q) => $q->where('implements.id', $request->integer('implement_id')));
        }

        if ($request->filled('min_hp')) {
            $query->where('horsepower', '>=', $request->integer('min_hp'));
        }

        if ($request->filled('lat') && $request->filled('lng')) {
            $query->withinRadius(
                (float) $request->input('lat'),
                (float) $request->input('lng'),
                (float) $request->input('radius_km', 50),
            );
        }

        return TractorResource::collection(
            $query->paginate($request->integer('per_page', 20))
        );
    }

    public function show(Tractor $tractor): TractorResource
    {
        return TractorResource::make(
            $tractor->load(['owner', 'operator', 'implements', 'services'])
        );
    }
}
