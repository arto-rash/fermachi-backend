<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Http\Requests\StoreEquipmentRequest;
use App\Http\Resources\EquipmentResource;
use App\Models\Equipment;
use App\Notifications\TractorAccountNotification;
use App\Support\AdminAudit;
use App\Support\Documents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * @group Admin
 *
 * One tractor for admins (FLOWS.md "Traktor işi" → Tractor approval): look at
 * its texpasport, approve or reject it, or correct what the owner entered.
 * An admin's edit does not send it back for review. Every action is logged.
 */
class AdminEquipmentController extends EquipmentController
{
    /**
     * A short-lived link to the tractor's texpasport (private disk), its
     * front or (?side=back) its back; every look is logged.
     */
    public function texpasport(Request $request, Equipment $equipment): JsonResponse
    {
        $back = $request->query('side') === 'back';
        $path = $back ? $equipment->texpasport_back_path : $equipment->texpasport_path;
        abort_unless(Documents::exists($path), 404);
        $owner = $equipment->user;
        AdminAudit::record($request->user(), AdminAction::DocumentViewed, AdminAudit::USER, $owner?->id, $owner?->name, [
            'document' => $back ? 'texpasport_back' : 'texpasport',
            'equipment_id' => $equipment->id,
        ]);

        return response()->json(['url' => Documents::temporaryUrl($path)]);
    }

    /** Approve or reject (with a reason) a tractor; the owner is told. */
    public function decide(Request $request, Equipment $equipment, string $decision): EquipmentResource
    {
        abort_unless(in_array($decision, ['approve', 'reject'], true), 404);
        $reason = $decision === 'reject'
            ? $request->validate(['reason' => ['required', 'string', 'max:300']])['reason']
            : null;
        $approved = $decision === 'approve';

        $equipment->forceFill([
            'approval_status' => $approved ? Equipment::APPROVED : Equipment::REJECTED,
            'approval_reason' => $reason,
            'reviewed_at' => now(),
        ])->save();
        AdminAudit::record(
            $request->user(),
            $approved ? AdminAction::EquipmentApproved : AdminAction::EquipmentRejected,
            AdminAudit::EQUIPMENT,
            $equipment->id,
            $equipment->name,
            array_filter(['reason' => $reason, 'owner_id' => $equipment->user_id]),
        );
        $equipment->user?->notify(new TractorAccountNotification(
            $approved ? 'equipment_approved' : 'equipment_rejected',
            $reason,
            ['name' => $equipment->name, 'equipment_id' => $equipment->id],
        ));

        return EquipmentResource::make($equipment->load(['category', 'functions']));
    }

    /**
     * Correct a tractor as the owner would (same rules), except the
     * texpasport, which only the owner sends. Stays approved or pending as it
     * was; the changes are logged from → to.
     */
    public function adminUpdate(Request $request, Equipment $equipment): EquipmentResource
    {
        $data = $request->validate(StoreEquipmentRequest::fieldRules());

        $changes = DB::transaction(function () use ($equipment, $data) {
            $equipment->load('functions');
            $beforeWorks = $this->worksOf($equipment);
            $equipment->fill(Arr::except($data, ['function_ids', 'services']));
            $changes = collect($equipment->getDirty())
                ->map(fn ($v, $k) => ['from' => $this->plain($equipment->getOriginal($k)), 'to' => $this->plain($equipment->getAttribute($k))])
                ->filter(fn ($c) => json_encode($c['from']) !== json_encode($c['to']))
                ->all();
            $equipment->save();
            $this->syncFunctions($equipment, $data);
            $afterWorks = $this->worksOf($equipment->load('functions'));
            if ($beforeWorks !== $afterWorks) {
                $changes['services'] = ['from' => $beforeWorks, 'to' => $afterWorks];
            }

            return $changes;
        });
        if ($changes !== []) {
            AdminAudit::record($request->user(), AdminAction::EquipmentUpdated, AdminAudit::EQUIPMENT, $equipment->id, $equipment->name, [
                'changes' => $changes,
                'owner_id' => $equipment->user_id,
            ]);
        }

        return EquipmentResource::make($equipment->load(['category', 'functions']));
    }

    /** @return array<int, array{category_id: int, price_per_ha: float|null, ha_per_day: float|null}> */
    private function worksOf(Equipment $equipment): array
    {
        return $equipment->functions->sortBy('id')->map(fn ($f) => [
            'category_id' => $f->id,
            'price_per_ha' => $f->pivot?->price_per_ha !== null ? (float) $f->pivot->price_per_ha : null,
            'ha_per_day' => $f->pivot?->ha_per_day !== null ? (float) $f->pivot->ha_per_day : null,
        ])->values()->all();
    }

    private function plain(mixed $v): mixed
    {
        if ($v instanceof \DateTimeInterface) {
            return $v->format(DATE_ATOM);
        }

        return is_string($v) && is_numeric($v) ? (float) $v : $v;
    }
}
