<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFarmRequest;
use App\Http\Resources\FarmResource;
use App\Models\Farm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * @group Farms
 *
 * Endpoints farmers use to manage their own farms.
 */
class FarmController extends Controller
{
    use Paginates;

    public function index(Request $request): AnonymousResourceCollection
    {
        return FarmResource::collection(
            $request->user()->farms()->with('sectors')->latest()->paginate($this->perPage($request))
        );
    }

    public function store(StoreFarmRequest $request): JsonResponse
    {
        $data = $request->validated();
        $sectorIds = $data['sector_ids'] ?? [];
        unset($data['sector_ids']);

        $farm = $request->user()->farms()->create($data);
        $farm->sectors()->sync($sectorIds);

        return FarmResource::make($farm->load('sectors'))->response()->setStatusCode(201);
    }

    public function show(Request $request, Farm $farm): FarmResource
    {
        $this->authorize('view', $farm);

        return FarmResource::make($farm->load('owner', 'sectors'));
    }

    public function update(StoreFarmRequest $request, Farm $farm): FarmResource
    {
        $this->authorize('update', $farm);
        $data = $request->validated();

        // Only touch sectors when the client actually sends them.
        if (array_key_exists('sector_ids', $data)) {
            $farm->sectors()->sync($data['sector_ids'] ?? []);
        }
        unset($data['sector_ids']);

        $farm->update($data);

        return FarmResource::make($farm->load('sectors'));
    }

    public function destroy(Request $request, Farm $farm): JsonResponse
    {
        $this->authorize('delete', $farm);
        $farm->delete();

        return response()->json(null, 204);
    }
}
