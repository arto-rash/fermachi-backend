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
            $request->user()->farms()->latest()->paginate($this->perPage($request))
        );
    }

    public function store(StoreFarmRequest $request): JsonResponse
    {
        $farm = $request->user()->farms()->create($request->validated());

        return FarmResource::make($farm)->response()->setStatusCode(201);
    }

    public function show(Request $request, Farm $farm): FarmResource
    {
        $this->authorize('view', $farm);

        return FarmResource::make($farm->load('owner'));
    }

    public function update(StoreFarmRequest $request, Farm $farm): FarmResource
    {
        $this->authorize('update', $farm);
        $farm->update($request->validated());

        return FarmResource::make($farm);
    }

    public function destroy(Request $request, Farm $farm): JsonResponse
    {
        $this->authorize('delete', $farm);
        $farm->delete();

        return response()->json(null, 204);
    }
}
