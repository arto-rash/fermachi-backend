<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingType;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreEquipmentRequest;
use App\Http\Resources\EquipmentResource;
use App\Models\Category;
use App\Models\Equipment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * @group Equipment
 *
 * The machinery a user owns (tractors, drones, sprayers, …). Owning matching
 * equipment is what lets a user claim a category's open request, and is how
 * nearby open-request notifications are targeted.
 */
class EquipmentController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return EquipmentResource::collection(
            $request->user()->equipment()->with(['category', 'functions'])->latest()->paginate(50)
        );
    }

    public function store(StoreEquipmentRequest $request): JsonResponse
    {
        $equipment = DB::transaction(function () use ($request) {
            $data = $request->validated();
            $equipment = $request->user()->equipment()->create(Arr::except($data, ['function_ids']));
            $equipment->functions()->sync($this->serviceFunctionIds($data['function_ids'] ?? []));

            return $equipment;
        });

        return EquipmentResource::make($equipment->load(['category', 'functions']))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Equipment $equipment): EquipmentResource
    {
        $this->authorize('view', $equipment);

        return EquipmentResource::make($equipment->load(['category', 'functions']));
    }

    public function update(StoreEquipmentRequest $request, Equipment $equipment): EquipmentResource
    {
        $this->authorize('update', $equipment);

        DB::transaction(function () use ($request, $equipment) {
            $data = $request->validated();
            $equipment->update(Arr::except($data, ['function_ids']));
            if (array_key_exists('function_ids', $data)) {
                $equipment->functions()->sync($this->serviceFunctionIds($data['function_ids'] ?? []));
            }
        });

        return EquipmentResource::make($equipment->load(['category', 'functions']));
    }

    public function destroy(Request $request, Equipment $equipment): JsonResponse
    {
        $this->authorize('delete', $equipment);
        $equipment->delete();

        return response()->json(null, 204);
    }

    /**
     * Keep only the ids that are real `service` categories — functions describe
     * the work a machine performs, which is always a service.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    protected function serviceFunctionIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        return Category::query()
            ->whereIn('id', $ids)
            ->where('type', ListingType::Service->value)
            ->pluck('id')
            ->all();
    }
}
