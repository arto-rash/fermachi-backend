<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTractorRequest;
use App\Http\Resources\TractorResource;
use App\Models\Tractor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Owner: Tractors
 *
 * CRUD for tractors owned by the authenticated user.
 */
class OwnerTractorController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return TractorResource::collection(
            $request->user()->ownedTractors()
                ->with(['operator', 'implements', 'services'])
                ->latest()
                ->paginate(20)
        );
    }

    public function store(StoreTractorRequest $request): JsonResponse
    {
        $data = $request->validated();
        $implements = $data['implements'] ?? [];
        $services = $data['services'] ?? [];
        unset($data['implements'], $data['services']);

        $tractor = $request->user()->ownedTractors()->create($data);

        if ($implements) {
            $tractor->implements()->sync($implements);
        }
        if ($services) {
            $tractor->services()->sync($services);
        }

        return TractorResource::make($tractor->load(['operator', 'implements', 'services']))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Tractor $tractor): TractorResource
    {
        $this->authorize('view', $tractor);

        return TractorResource::make(
            $tractor->load(['owner', 'operator', 'implements', 'services'])
        );
    }

    public function update(StoreTractorRequest $request, Tractor $tractor): TractorResource
    {
        $this->authorize('update', $tractor);

        $data = $request->validated();
        $implements = $data['implements'] ?? null;
        $services = $data['services'] ?? null;
        unset($data['implements'], $data['services']);

        $tractor->update($data);

        if ($implements !== null) {
            $tractor->implements()->sync($implements);
        }
        if ($services !== null) {
            $tractor->services()->sync($services);
        }

        return TractorResource::make($tractor->load(['operator', 'implements', 'services']));
    }

    public function destroy(Request $request, Tractor $tractor): JsonResponse
    {
        $this->authorize('delete', $tractor);
        $tractor->delete();

        return response()->json(null, 204);
    }
}
