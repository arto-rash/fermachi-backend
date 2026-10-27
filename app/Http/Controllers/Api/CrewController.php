<?php

namespace App\Http\Controllers\Api;

use App\Enums\ApprovalState;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\RegisterRequest;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\OperatorProfile;
use App\Models\User;
use App\Notifications\TractorAccountNotification;
use App\Rules\AzerbaijaniMobile;
use App\Services\Sms\SmsGateway;
use App\Support\AzPhone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * @group Crew
 *
 * A company's drivers (FLOWS.md "Traktor işi" → Şirkət operatorları). A
 * company owner assigns operators to its tractors; an operator then takes
 * jobs with them, the company being the job's provider. The crew is simply
 * everyone assigned to at least one of the company's tractors.
 */
class CrewController extends Controller
{
    public function __construct(private readonly SmsGateway $sms) {}

    /** My operators, each with the tractors of mine they drive, and my tractors. */
    public function index(Request $request): JsonResponse
    {
        $company = $this->company($request);

        return response()->json([
            'data' => $this->crew($company)->orderBy('name')->get()->map(fn (User $u) => $this->row($u))->values(),
            'tractors' => $this->tractors($company)->get(['id', 'name'])->map(fn (Equipment $e) => ['id' => $e->id, 'name' => $e->name])->values(),
        ]);
    }

    /** Whether a number has an account, and its name. Nothing else, to avoid account fishing. */
    public function lookup(Request $request): JsonResponse
    {
        $this->company($request);
        $request->validate(['phone' => ['required', 'string', 'max:32']]);
        $user = $this->findByPhone(AzPhone::toAzMobile($request->string('phone')->toString()));

        return response()->json(['exists' => $user !== null, 'name' => $user?->name]);
    }

    /**
     * Add an operator by phone. An existing account is assigned at once and
     * notified; otherwise `name` is required and the account is created,
     * approved, and told by SMS (first sign-in through password reset).
     */
    public function store(Request $request): JsonResponse
    {
        $company = $this->company($request);
        $request->merge(['phone' => AzPhone::normalize($request->input('phone')) ?? $request->input('phone')]);
        $data = $request->validate([
            'phone' => ['required', 'string', new AzerbaijaniMobile],
            'name' => ['nullable', 'string', 'max:120'],
        ] + $this->assignmentRules());
        $ids = $this->equipmentIds($company, $data);
        if ($ids === []) {
            throw ValidationException::withMessages(['equipment_ids' => [__('messages.crew_tractors_required')]]);
        }

        $user = $this->findByPhone($data['phone']);
        if ($user && $user->id === $company->id) {
            throw ValidationException::withMessages(['phone' => [__('messages.crew_self')]]);
        }
        if ($user && ($user->isAdmin() || ! $user->is_active)) {
            throw ValidationException::withMessages(['phone' => [__('messages.crew_unavailable')]]);
        }
        if (! $user && blank($data['name'] ?? null)) {
            throw ValidationException::withMessages(['name' => [__('messages.crew_name_required')]]);
        }
        if (! $user) {
            RegisterRequest::fullName('name', $data['name'], fn ($m) => throw ValidationException::withMessages(['name' => [$m]]));
        }
        $wasCrew = $user !== null && $this->crew($company)->whereKey($user->id)->exists();

        $operator = DB::transaction(function () use ($company, $user, $data, $ids) {
            $operator = $user ?? $this->createAccount($company, $data['phone'], trim($data['name']));
            $this->makeOperator($operator);
            $this->assign($company, $operator, $ids);

            return $operator;
        });

        if (! $user) {
            $this->text($operator, $company);
        } elseif (! $wasCrew) {
            $operator->notify(new TractorAccountNotification('crew_added', null, ['company' => $company->companyName()]));
        }

        return response()->json(['data' => $this->row($this->crewMember($company, $operator->id))], 201);
    }

    /** Replace which of my tractors they drive. An empty list removes them. */
    public function update(Request $request, User $operator): JsonResponse
    {
        $company = $this->company($request);
        abort_unless($this->crew($company)->whereKey($operator->id)->exists(), 404);
        $data = $request->validate($this->assignmentRules());
        $this->assign($company, $operator, $this->equipmentIds($company, $data));

        $member = $this->crewMember($company, $operator->id);

        return response()->json(['data' => $member ? $this->row($member) : $this->row($operator->setRelation('assignedEquipment', collect()))]);
    }

    /** Remove them from all my tractors. */
    public function destroy(Request $request, User $operator): JsonResponse
    {
        $company = $this->company($request);
        abort_unless($this->crew($company)->whereKey($operator->id)->exists(), 404);
        $this->assign($company, $operator, []);

        return response()->json(null, 204);
    }

    private function company(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->isCompanyOwner(), 403, __('messages.crew_company_only'));

        return $user;
    }

    /** @return array<string, mixed> */
    private function assignmentRules(): array
    {
        return [
            'all' => ['nullable', 'boolean'],
            'equipment_ids' => ['nullable', 'array'],
            'equipment_ids.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * The tractors chosen: every one of mine for `all` (the current ones
     * only), else the ids given, each of which must be mine.
     *
     * @return list<int>
     */
    private function equipmentIds(User $company, array $data): array
    {
        if (! empty($data['all'])) {
            return $this->tractors($company)->pluck('id')->all();
        }
        $ids = array_values(array_unique(array_map('intval', $data['equipment_ids'] ?? [])));
        if ($ids !== [] && $this->tractors($company)->whereIn('id', $ids)->count() !== count($ids)) {
            throw ValidationException::withMessages(['equipment_ids' => [__('messages.crew_tractor_not_yours')]]);
        }

        return $ids;
    }

    /** @return Builder<Equipment> */
    private function tractors(User $company): Builder
    {
        return Equipment::query()
            ->where('user_id', $company->id)
            ->whereHas('category', fn ($c) => $c->where('slug', 'tractor'))
            ->orderBy('id');
    }

    /** @return Builder<User> */
    private function crew(User $company): Builder
    {
        $mine = fn ($e) => $e->where('equipment.user_id', $company->id);

        return User::query()
            ->whereHas('assignedEquipment', $mine)
            ->with(['assignedEquipment' => fn ($e) => $mine($e)->select('equipment.id')]);
    }

    private function crewMember(User $company, int $id): ?User
    {
        return $this->crew($company)->whereKey($id)->first();
    }

    /** @return array<string, mixed> */
    private function row(User $u): array
    {
        return [
            'id' => $u->id,
            'name' => $u->name,
            'phone' => $u->phone,
            'avatar_url' => $u->avatar_url,
            'equipment_ids' => $u->assignedEquipment->pluck('id')->sort()->values()->all(),
        ];
    }

    /** @param list<int> $ids */
    private function assign(User $company, User $operator, array $ids): void
    {
        /** @var Collection<int, int> $mine */
        $mine = $this->tractors($company)->pluck('id');
        $operator->assignedEquipment()->detach($mine->diff($ids)->values()->all());
        $operator->assignedEquipment()->syncWithoutDetaching($ids);
    }

    private function findByPhone(?string $e164): ?User
    {
        if ($e164 === null) {
            return null;
        }

        // Digits, as login matches, so a legacy "+994 50…" row is found too.
        return User::whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') = ?", [preg_replace('/\D/', '', $e164)])->first();
    }

    /** A new account the company vouches for, based where the company is. */
    private function createAccount(User $company, string $phone, string $name): User
    {
        $user = User::create([
            'name' => $name,
            'phone' => $phone,
            'password' => Hash::make(Str::random(40)),
            'country' => $company->country,
            'region' => $company->region,
            'home_lat' => $company->home_lat,
            'home_lng' => $company->home_lng,
            'locale' => 'az',
        ]);
        $user->assignRole(UserRole::Member->value);

        return $user;
    }

    /** An approved operator (the company vouches), with a driving profile. */
    private function makeOperator(User $user): void
    {
        $user->forceFill(['is_operator' => true]);
        if ($user->operator_status !== ApprovalState::Approved) {
            $user->forceFill(['operator_status' => ApprovalState::Approved, 'operator_reviewed_at' => now()]);
        }
        $user->save();

        $profile = OperatorProfile::firstOrCreate(['user_id' => $user->id], [
            'home_lat' => $user->home_lat,
            'home_lng' => $user->home_lng,
        ]);
        if ($tractor = Category::where('slug', 'tractor')->value('id')) {
            $profile->machineTypes()->syncWithoutDetaching([$tractor]);
        }
    }

    /** Tell the new account how to get in. A failed SMS never undoes the add. */
    private function text(User $operator, User $company): void
    {
        try {
            $this->sms->send($operator->phone, __('messages.crew_sms', ['company' => $company->companyName()], 'az'));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
