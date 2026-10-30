<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdminAction;
use App\Enums\ApprovalState;
use App\Http\Controllers\Concerns\Paginates;
use App\Http\Controllers\Controller;
use App\Http\Resources\OperatorProfileResource;
use App\Http\Resources\TractorServiceResource;
use App\Http\Resources\UserResource;
use App\Models\Equipment;
use App\Models\Setting;
use App\Models\TractorService;
use App\Models\User;
use App\Notifications\TractorAccountNotification;
use App\Support\AdminAudit;
use App\Support\AdminInbox;
use App\Support\Documents;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * @group Admin
 *
 * The tractor side for admins (FLOWS.md "Traktor işi" → Admin): approving
 * owners (a company with a VÖEN, or a person with a FIN and ID card) and
 * operators (licence), and the reference prices
 * and fuel price the planning and the order wizard use. Every decision lands
 * in the action log.
 */
class AdminTractorController extends Controller
{
    use Paginates;

    /** Owners, operators and tractors waiting for review, longest-waiting first. */
    public function approvals(Request $request): JsonResponse
    {
        $request->validate(['type' => ['nullable', Rule::in(['owner', 'operator', 'tractor'])]]);
        $query = AdminInbox::pendingApprovals()->with(['ownerProfile', 'operatorProfile.machineTypes']);
        match ($request->string('type')->toString()) {
            'owner' => $query->where('owner_status', ApprovalState::Pending->value),
            'operator' => $query->where('operator_status', ApprovalState::Pending->value),
            'tractor' => $query->whereHas('equipment', fn ($e) => AdminInbox::pendingTractors($e)),
            default => null,
        };
        $page = $query->paginate($this->perPage($request));

        return response()->json([
            'data' => $page->getCollection()->map(fn (User $u) => self::approvalRow($request, $u))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** The tractor side of one account, for the user page and the review. */
    public function account(Request $request, User $user): JsonResponse
    {
        $user->load(['ownerProfile', 'operatorProfile.machineTypes']);

        return response()->json(['data' => self::approvalRow($request, $user)]);
    }

    /**
     * A short-lived link to an applicant's ID card or driving licence. The
     * files are private; every look is logged.
     */
    public function document(Request $request, User $user, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, ['id', 'licence'], true), 404);
        $path = $kind === 'id' ? $user->ownerProfile?->id_document_path : $user->operatorProfile?->licence_document_path;
        abort_unless(Documents::exists($path), 404);
        AdminAudit::record($request->user(), AdminAction::DocumentViewed, AdminAudit::USER, $user->id, $user->name, ['document' => $kind]);

        return response()->json(['url' => Documents::temporaryUrl($path)]);
    }

    /**
     * Approve or reject one side. An owner who drives their own tractor sent
     * both sides on one form, so deciding the owner side decides the pending
     * operator side with it: one review, one message.
     */
    public function decide(Request $request, User $user, string $side, string $decision): JsonResponse
    {
        abort_unless(in_array($side, ['owner', 'operator'], true) && in_array($decision, ['approve', 'reject'], true), 404);
        $flag = $side === 'owner' ? 'is_tractor_owner' : 'is_operator';
        abort_unless((bool) $user->{$flag}, 422, __('messages.tractor_not_applied'));
        abort_unless($user->{"{$side}_status"} === ApprovalState::Pending, 422, __('messages.tractor_not_pending'));

        $reason = null;
        if ($decision === 'reject') {
            $reason = $request->validate(['reason' => ['required', 'string', 'max:300']])['reason'];
        }
        $approved = $decision === 'approve';
        $sides = [$side];
        if ($side === 'owner' && $user->ownerProfile?->drives_self && $user->is_operator && $user->operator_status === ApprovalState::Pending) {
            $sides[] = 'operator';
        }
        foreach ($sides as $s) {
            $user->forceFill([
                "{$s}_status" => $approved ? ApprovalState::Approved : ApprovalState::Rejected,
                "{$s}_reviewed_at" => now(),
                "{$s}_rejection_reason" => $reason,
            ]);
            $action = match ([$s, $approved]) {
                ['owner', true] => AdminAction::OwnerApproved,
                ['owner', false] => AdminAction::OwnerRejected,
                ['operator', true] => AdminAction::OperatorApproved,
                default => AdminAction::OperatorRejected,
            };
            AdminAudit::record($request->user(), $action, AdminAudit::USER, $user->id, $user->name, array_filter(['reason' => $reason]));
        }
        $user->save();
        $user->notify(new TractorAccountNotification($side.($approved ? '_approved' : '_rejected'), $reason));

        $user->load(['ownerProfile', 'operatorProfile.machineTypes']);

        return response()->json(['data' => self::approvalRow($request, $user)]);
    }

    /** All works (inactive too) and the fuel price. */
    public function services(): JsonResponse
    {
        return response()->json([
            'data' => TractorServiceResource::collection(TractorService::with('category.parent')->orderBy('sort_order')->get()),
            'fuel_price_per_l' => TractorService::fuelPrice(),
        ]);
    }

    public function updateService(Request $request, TractorService $service): TractorServiceResource
    {
        $data = $request->validate([
            'reference_price_per_ha' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'fuel_l_per_ha' => ['sometimes', 'numeric', 'min:0', 'max:1000'],
            'operator_rate_per_ha' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
            // A photo from uploads/image; null goes back to the apps' own.
            'image_url' => ['sometimes', 'nullable', 'url', 'max:512'],
            // Months 1–12 it is in season (the home row); empty = never.
            'season_months' => ['sometimes', 'array', 'max:12'],
            'season_months.*' => ['integer', 'between:1,12', 'distinct'],
            // A new price for the jobs still open too (waiting or under way).
            'apply_to_open_jobs' => ['sometimes', 'boolean'],
        ]);
        $applyToOpen = (bool) Arr::pull($data, 'apply_to_open_jobs', false);
        if (array_key_exists('season_months', $data)) {
            $data['season_months'] = collect($data['season_months'])->map(fn ($m) => (int) $m)->unique()->sort()->values()->all();
        }
        $before = $service->only(array_keys($data));
        $service->update($data);
        $changes = collect($data)
            ->filter(fn ($v, $k) => json_encode($before[$k]) !== json_encode($service->{$k}))
            // Numbers as numbers in the log ("67 → 70", not "67.00 → 70.00").
            ->map(fn ($v, $k) => ['from' => $this->plain($before[$k]), 'to' => $this->plain($service->{$k})])
            ->all();
        $openJobs = $applyToOpen && isset($data['reference_price_per_ha'])
            ? $this->repriceOpenJobs($service->category_id, (float) $data['reference_price_per_ha'])
            : 0;
        if ($changes !== [] || $openJobs > 0) {
            AdminAudit::record($request->user(), AdminAction::TractorServiceUpdated, AdminAudit::TRACTOR_SERVICE, $service->id, $service->category?->name,
                ['changes' => $changes] + ($openJobs > 0 ? ['open_jobs_repriced' => $openJobs] : []));
        }

        return TractorServiceResource::make($service->load('category.parent'))->additional(['open_jobs_updated' => $openJobs]);
    }

    /**
     * Move this work's open jobs (waiting for a driver or under way) to a new
     * per-hectare price; finished and cancelled ones keep theirs. Returns how
     * many jobs changed.
     */
    private function repriceOpenJobs(int $categoryId, float $perHa): int
    {
        $open = DB::table('bookings')->where('category_id', $categoryId)->whereIn('status', ['pending', 'accepted', 'scheduled', 'in_progress']);
        $ids = (clone $open)->where(fn ($q) => $q
            ->where(fn ($q) => $q->whereNotNull('offered_price_per_ha')->where('offered_price_per_ha', '!=', $perHa))
            ->orWhere(fn ($q) => $q->whereNotNull('price_per_ha')->where('price_per_ha', '!=', $perHa)))
            ->pluck('id');
        (clone $open)->whereNotNull('offered_price_per_ha')->update(['offered_price_per_ha' => $perHa]);
        (clone $open)->whereNotNull('price_per_ha')->update(['price_per_ha' => $perHa]);

        return $ids->count();
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['fuel_price_per_l' => ['required', 'numeric', 'min:0', 'max:100']]);
        $before = TractorService::fuelPrice();
        Setting::putValue('tractor.fuel_price_per_l', (float) $data['fuel_price_per_l']);
        if ($before !== (float) $data['fuel_price_per_l']) {
            AdminAudit::record($request->user(), AdminAction::SettingsTractorUpdated, AdminAudit::SETTINGS, null, null, [
                'changes' => ['fuel_price_per_l' => ['from' => $before, 'to' => (float) $data['fuel_price_per_l']]],
            ]);
        }

        return response()->json(['fuel_price_per_l' => TractorService::fuelPrice()]);
    }

    /**
     * One account's tractor side (also the inbox preview rows).
     *
     * @return array<string, mixed>
     */
    public static function approvalRow(Request $request, User $u): array
    {
        // What the admin checks: each tractor as entered.
        $tractorList = Equipment::where('user_id', $u->id)
            ->whereHas('category', fn ($c) => $c->where('slug', 'tractor'))
            ->orderBy('id')
            ->get()
            ->map(fn (Equipment $e) => [
                'id' => $e->id,
                'name' => $e->name,
                'make' => $e->make,
                'model' => $e->model,
                'year' => $e->year,
                'horsepower' => $e->horsepower,
                'plate_number' => $e->plate_number,
                'serial_number' => $e->serial_number,
                'photo_url' => collect($e->photos ?? [])->first(),
                'notes' => $e->notes,
                'is_active' => (bool) $e->is_active,
                // The admin's check of this tractor (Tractor approval).
                'approval_status' => $e->approval_status,
                'approval_reason' => $e->approval_reason,
                'has_texpasport' => Documents::exists($e->texpasport_path),
                'has_texpasport_back' => Documents::exists($e->texpasport_back_path),
            ])
            ->values();

        return [
            'user' => UserResource::make($u)->resolve($request),
            // Also outside `owner`: an operator-only account can own a tractor.
            'tractor_list' => $tractorList,
            // The ID card is the person's, not the owner side's: it stays
            // visible when an owner+driver becomes a driver only.
            'has_id_document' => Documents::exists($u->ownerProfile?->id_document_path),
            'tractor_strikes' => (int) $u->tractor_strikes,
            'owner' => $u->is_tractor_owner ? [
                'status' => $u->owner_status?->value ?? 'none',
                'kind' => $u->ownerProfile?->kind,
                'business_name' => $u->ownerProfile?->business_name,
                'voen' => $u->ownerProfile?->voen,
                'fin' => $u->ownerProfile?->fin,
                'has_id_document' => Documents::exists($u->ownerProfile?->id_document_path),
                'drives_self' => (bool) $u->ownerProfile?->drives_self,
                'tractors' => Equipment::where('user_id', $u->id)->whereHas('category', fn ($c) => $c->where('slug', 'tractor'))->count(),
                'tractors_pending' => AdminInbox::pendingTractors(Equipment::where('user_id', $u->id))->count(),
                'tractor_list' => $tractorList,
                'reviewed_at' => $u->owner_reviewed_at?->toIso8601String(),
                'rejection_reason' => $u->owner_rejection_reason,
                'submitted_at' => $u->ownerProfile?->updated_at?->toIso8601String(),
            ] : null,
            'operator' => $u->is_operator ? [
                'status' => $u->operator_status?->value ?? 'none',
                'profile' => $u->operatorProfile ? OperatorProfileResource::make($u->operatorProfile)->resolve($request) : null,
                'has_licence_document' => Documents::exists($u->operatorProfile?->licence_document_path),
                'reviewed_at' => $u->operator_reviewed_at?->toIso8601String(),
                'rejection_reason' => $u->operator_rejection_reason,
                'submitted_at' => $u->operatorProfile?->updated_at?->toIso8601String(),
            ] : null,
        ];
    }

    private function plain(mixed $v): mixed
    {
        return is_string($v) && is_numeric($v) ? (float) $v : $v;
    }
}
