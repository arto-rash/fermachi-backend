<?php

namespace App\Http\Controllers\Api;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\PhoneVerification;
use App\Models\User;
use App\Services\Sms\OtpService;
use App\Support\AzPhone;
use App\Support\Cities;
use App\Support\RegionMove;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * @group Authentication
 */
class AuthController extends Controller
{
    public function __construct(private readonly OtpService $otp) {}

    /**
     * Register a new user.
     *
     * The phone is proven before the account exists: the wizard sends a code
     * (OtpController@request), the member answers it (OtpController@verify), and
     * the resulting `otp_token` is spent here. Verify-then-create, so an
     * abandoned signup never squats a phone number and every account that
     * exists has a confirmed number.
     *
     * Every user gets the base `member` capability – a single account can both
     * buy (place bookings/orders) and sell (publish listings). Returns a Sanctum
     * bearer token.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        if (! $this->otp->consumeToken($data['otp_token'], $data['phone'], PhoneVerification::PURPOSE_REGISTER)) {
            throw ValidationException::withMessages([
                'otp_token' => [__('auth.otp_token_invalid')],
            ]);
        }

        // Repeated-registration testing: the test number bypasses uniqueness, so
        // free it by anonymizing any prior account with it. This keeps exactly
        // one live account on the number, so login-by-phone stays unambiguous.
        if (AzPhone::isTestPhone($data['phone'])) {
            User::where('phone', $data['phone'])->get()->each(function (User $existing): void {
                $existing->tokens()->delete();
                $existing->forceFill([
                    'phone' => null,
                    'is_active' => false,
                    'suspended_at' => now(),
                ])->save();
            });
        }

        $user = User::create([
            'name' => $data['name'],
            // Optional now: an account is a phone and a password.
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'],
            'phone_verified_at' => now(),
            'password' => Hash::make($data['password']),
            'country' => $data['country'] ?? null,
            // One of Azerbaijan's regions (config/cities.php), else the nearest to home.
            'region' => Cities::resolve($data['region'] ?? null, $data['home_lat'] ?? null, $data['home_lng'] ?? null),
            'home_lat' => $data['home_lat'] ?? null,
            'home_lng' => $data['home_lng'] ?? null,
            // Stored so notifications + in-app copy match the language the
            // member signed up in; Azerbaijani is the default.
            'locale' => $data['locale'] ?? 'az',
            'is_farmer' => $data['is_farmer'] ?? false,
            'is_seller' => $data['is_seller'] ?? false,
            'is_tractor_owner' => $data['is_tractor_owner'] ?? false,
            'is_operator' => $data['is_operator'] ?? false,
            'terms_accepted_at' => now(),
        ]);

        $user->assignRole(UserRole::Member->value);

        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => UserResource::make($user),
        ], 201);
    }

    /**
     * Log a user in and issue a token.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $data = $request->validated();

        // Match on digits, not the exact string: a legacy row may hold the
        // number in a non-canonical shape ("+994 103120665" with a space) that
        // the normalized input never equals. Comparing digit-only forms makes
        // login resilient to however the phone was stored or typed.
        $digits = preg_replace('/\D/', '', $data['phone']);
        $user = User::whereRaw("regexp_replace(phone, '[^0-9]', '', 'g') = ?", [$digits])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'phone' => [__('auth.failed')],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'phone' => [__('auth.suspended')],
            ]);
        }

        $token = $user->createToken($data['device_name'] ?? 'api')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => UserResource::make($user),
        ]);
    }

    /**
     * Get the authenticated user.
     */
    public function me(Request $request): UserResource
    {
        return UserResource::make($request->user()->load(['sellerProfile.categories', 'ownerProfile']));
    }

    /**
     * Update the authenticated user's profile.
     */
    public function updateProfile(Request $request): UserResource
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            // No `phone` here on purpose. It is the member's login and it is
            // proven by SMS, so letting it be edited freely would make that
            // proof meaningless. Changing it needs a fresh code, which is a
            // flow of its own.
            'email' => ['nullable', 'email:rfc', 'max:160', 'unique:users,email,'.$user->id],
            'avatar_url' => ['nullable', 'string', 'max:2048'],
            'region' => ['nullable', 'string', 'max:120'],
            'country' => ['nullable', 'string', 'size:2'],
            'locale' => ['nullable', 'string', 'max:8'],
            'home_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'home_lng' => ['nullable', 'numeric', 'between:-180,180'],
            // Account types (Profile → Hesab növləri). Owner and operator still
            // need approval; switching one on only opens its setup.
            'is_farmer' => ['sometimes', 'boolean'],
            'is_seller' => ['sometimes', 'boolean'],
            'is_tractor_owner' => ['sometimes', 'boolean'],
            'is_operator' => ['sometimes', 'boolean'],
        ], [
            'email.unique' => __('auth.email_taken'),
        ]);

        // An account always has at least one type.
        $flags = ['is_farmer', 'is_seller', 'is_tractor_owner', 'is_operator'];
        if (array_intersect(array_keys($data), $flags) !== []) {
            $after = collect($flags)->mapWithKeys(fn ($f) => [$f => (bool) ($data[$f] ?? $user->{$f})]);
            if (! $after->contains(true)) {
                throw ValidationException::withMessages(['is_farmer' => [__('messages.account_type_required')]]);
            }
        }

        if (array_key_exists('region', $data)) {
            $data['region'] = Cities::resolve($data['region'], $data['home_lat'] ?? $user->home_lat, $data['home_lng'] ?? $user->home_lng);
            // Nearby follows the rayon: home and the tractors based there move
            // to the new centre. A located point sent with it wins for home.
            $data = RegionMove::apply($user, $user->region, $data['region'], isset($data['home_lat'], $data['home_lng'])) + $data;
        }

        $user->update($data);

        return UserResource::make($user->fresh());
    }

    /**
     * Revoke the current access token.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => __('auth.logged_out')]);
    }

    /**
     * Delete the member's own account (#5). Blocked while there is unfinished
     * business — an active booking or escrow still held. Otherwise we scrub the
     * personal data, revoke every token, and soft-delete the row: it drops out of
     * every normal query but is kept so financial history (Payments) stays intact.
     */
    public function deleteAccount(Request $request): JsonResponse
    {
        $user = $request->user();

        $activeStatuses = [
            BookingStatus::Pending->value,
            BookingStatus::Accepted->value,
            BookingStatus::Scheduled->value,
            BookingStatus::InProgress->value,
        ];
        $hasActiveBooking = Booking::where(fn ($q) => $q->where('customer_id', $user->id)->orWhere('provider_id', $user->id))
            ->whereIn('status', $activeStatuses)
            ->exists();
        $hasHeldEscrow = Payment::where('status', PaymentStatus::Held->value)
            ->where(fn ($q) => $q->where('payer_id', $user->id)->orWhere('payee_id', $user->id))
            ->exists();

        if ($hasActiveBooking || $hasHeldEscrow) {
            throw ValidationException::withMessages([
                'account' => [__('auth.delete_blocked')],
            ]);
        }

        $user->forceFill([
            'name' => __('auth.deleted_name'),
            // Both are nullable and both are personal data, so they go rather
            // than getting a placeholder. Clearing the phone also frees the
            // number for a future signup.
            'email' => null,
            'phone' => null,
            'phone_verified_at' => null,
            'avatar_url' => null,
            'region' => null,
            'home_lat' => null,
            'home_lng' => null,
            'is_active' => false,
            'suspended_at' => now(),
            'password' => Hash::make(Str::random(48)),
        ])->save();

        $user->tokens()->delete();

        // Soft-delete the (now scrubbed) row: it drops out of every normal query
        // via the global scope, but stays for the financial history that
        // references it, resolvable through the withTrashed() relations.
        $user->delete();

        return response()->json(['message' => __('auth.account_deleted')]);
    }
}
