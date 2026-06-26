<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingType;
use App\Http\Controllers\Concerns\Paginates;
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
    use Paginates;

    /**
     * Which service functions each equipment TYPE can perform (by category slug).
     * A tractor pulls implements (plough, drill, baler, trailer…) but can't give
     * agronomy advice; a drone only sprays. Types not listed (and free-text
     * "Other") accept any service. Mirrored in the mobile + web forms.
     */
    protected const TYPE_FUNCTIONS = [
        'tractor' => ['plowing', 'harrowing', 'planting', 'spraying', 'baling', 'transport'],
        'harvester' => ['harvesting'],
        'drone' => ['spraying'],
        'sprayer-rig' => ['spraying'],
        'irrigation' => [],
    ];

    public function index(Request $request): AnonymousResourceCollection
    {
        return EquipmentResource::collection(
            $request->user()->equipment()->with(['category', 'functions'])->latest()->paginate($this->perPage($request, 50))
        );
    }

    public function store(StoreEquipmentRequest $request): JsonResponse
    {
        $equipment = DB::transaction(function () use ($request) {
            $data = $request->validated();
            $equipment = $request->user()->equipment()->create(Arr::except($data, ['function_ids']));
            $equipment->functions()->sync($this->serviceFunctionIds($data['function_ids'] ?? [], $data['category_id'] ?? null));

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
                $equipment->functions()->sync(
                    $this->serviceFunctionIds($data['function_ids'] ?? [], $equipment->category_id)
                );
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
     * Keep only the ids that are real `service` categories AND that the chosen
     * equipment type can actually perform (a tractor can't do agronomy advice).
     * Unknown / "Other" types (null or absent from the map) accept any service.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    protected function serviceFunctionIds(array $ids, ?int $typeCategoryId): array
    {
        if (empty($ids)) {
            return [];
        }

        $query = Category::query()
            ->whereIn('id', $ids)
            ->where('type', ListingType::Service->value);

        // Restrict to the functions this equipment TYPE supports, when known.
        $typeSlug = $typeCategoryId ? Category::find($typeCategoryId)?->slug : null;
        if ($typeSlug !== null && array_key_exists($typeSlug, self::TYPE_FUNCTIONS)) {
            $query->whereIn('slug', self::TYPE_FUNCTIONS[$typeSlug]);
        }

        return $query->pluck('id')->all();
    }
}
