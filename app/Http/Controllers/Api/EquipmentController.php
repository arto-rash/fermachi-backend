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
        'tractor' => [
            'plowing', 'harrowing', 'planting', 'spraying', 'baling', 'transport', 'soil-cultivation',
            // The tractor works (TractorServiceSeeder), each under one of the roots above.
            'primary-ploughing', 'second-ploughing', 'chisel', 'ripper',
            'harrow', 'rotary-harrow', 'tandem-disc',
            'cotton-sowing', 'cotton-resowing',
            'crop-spraying', 'fertilizer-spreading',
            'cultivation', 'rotary-cultivator', 'ridging', 'furrowing', 'residue-mulching',
            'disc-ripper', 'heavy-disc-harrow', 'crust-harrow', 'fertilizer-sowing',
            'fertilizer-cultivation', 'water-pump', 'cotton-picking', 'cotton-repicking', 'laser-levelling',
        ],
        'harvester' => ['harvesting'],
        'drone' => ['spraying'],
        'sprayer-rig' => ['spraying'],
        'irrigation' => [],
    ];

    /** My machines, then the company tractors I'm assigned to drive. */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();

        return EquipmentResource::collection(
            Equipment::query()->usableBy($user)
                ->with(self::RELATIONS)
                ->orderByRaw('(equipment.user_id = ?) desc', [$user->id])
                ->latest()
                ->paginate($this->perPage($request, 50))
        );
    }

    /** What EquipmentResource shows: works, the company behind an assigned tractor, an owner's operators. */
    private const RELATIONS = ['category', 'functions', 'user.ownerProfile', 'operators'];

    public function store(StoreEquipmentRequest $request): JsonResponse
    {
        $equipment = DB::transaction(function () use ($request) {
            $data = $request->validated();
            $equipment = $request->user()->equipment()->make($this->attributes($data, $request));
            // Every tractor waits for an admin (FLOWS.md "Traktor işi" →
            // Tractor approval); other types aren't reviewed.
            $equipment->forceFill([
                'texpasport_path' => $data['texpasport'] ?? null,
                'texpasport_back_path' => $data['texpasport_back'] ?? null,
                'approval_status' => StoreEquipmentRequest::isTractorType($equipment->category_id) ? Equipment::PENDING : Equipment::APPROVED,
            ])->save();
            $this->syncFunctions($equipment, $data);

            return $equipment;
        });

        return EquipmentResource::make($equipment->load(self::RELATIONS))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, Equipment $equipment): EquipmentResource
    {
        $this->authorize('view', $equipment);

        return EquipmentResource::make($equipment->load(self::RELATIONS));
    }

    public function update(StoreEquipmentRequest $request, Equipment $equipment): EquipmentResource
    {
        $this->authorize('update', $equipment);

        DB::transaction(function () use ($request, $equipment) {
            $data = $request->validated();
            $equipment->fill(Arr::except($data, ['function_ids', 'services', 'texpasport', 'texpasport_back']));
            if (! empty($data['texpasport'])) {
                $equipment->forceFill(['texpasport_path' => $data['texpasport']]);
            }
            if (! empty($data['texpasport_back'])) {
                $equipment->forceFill(['texpasport_back_path' => $data['texpasport_back']]);
            }
            // A new make, model, plate or texpasport is a different tractor
            // as far as the admin's check goes: back to review.
            $tractor = StoreEquipmentRequest::isTractorType($equipment->category_id);
            if ($tractor && ($equipment->isDirty(Equipment::REVIEWED_FIELDS) || $equipment->isDirty('category_id'))) {
                $equipment->forceFill(['approval_status' => Equipment::PENDING, 'approval_reason' => null, 'reviewed_at' => null]);
            } elseif (! $tractor && $equipment->approval_status !== Equipment::APPROVED) {
                $equipment->forceFill(['approval_status' => Equipment::APPROVED, 'approval_reason' => null]);
            }
            $equipment->save();
            $this->syncFunctions($equipment, $data);
        });

        return EquipmentResource::make($equipment->load(self::RELATIONS));
    }

    /**
     * Leave a company's tractor I was assigned to ("Tərk et"). Jobs already
     * taken with it stay mine to finish.
     */
    public function leave(Request $request, Equipment $equipment): JsonResponse
    {
        abort_unless($equipment->operators()->detach($request->user()->id) > 0, 404);

        return response()->json(null, 204);
    }

    public function destroy(Request $request, Equipment $equipment): JsonResponse
    {
        $this->authorize('delete', $equipment);
        $equipment->delete();

        return response()->json(null, 204);
    }

    /** New machines work from their owner's home until a base is set. */
    protected function attributes(array $data, Request $request): array
    {
        $attrs = Arr::except($data, ['function_ids', 'services', 'texpasport', 'texpasport_back']);
        if (! isset($attrs['base_lat']) && $request->user()->home_lat !== null) {
            $attrs['base_lat'] = $request->user()->home_lat;
            $attrs['base_lng'] = $request->user()->home_lng;
        }

        return $attrs;
    }

    /**
     * The works a machine does. `services` (with a rate and pace each) wins
     * over the older bare `function_ids`; neither sent leaves them as they are.
     */
    protected function syncFunctions(Equipment $equipment, array $data): void
    {
        if (array_key_exists('services', $data)) {
            $rows = collect($data['services'] ?? [])->keyBy('category_id');
            $allowed = $this->serviceFunctionIds($rows->keys()->all(), $equipment->category_id);
            $equipment->functions()->sync(collect($allowed)->mapWithKeys(fn ($id) => [$id => [
                'price_per_ha' => $rows[$id]['price_per_ha'] ?? null,
                'ha_per_day' => $rows[$id]['ha_per_day'] ?? null,
            ]])->all());
        } elseif (array_key_exists('function_ids', $data)) {
            $equipment->functions()->sync($this->serviceFunctionIds($data['function_ids'] ?? [], $equipment->category_id));
        }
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
