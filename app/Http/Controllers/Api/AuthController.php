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
use App\Models\User;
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
    /**
     * Register a new user.
     *
     * Every user gets the base `member` capability – a single account can both
     * buy (place bookings/orders) and sell (publish listings). Returns a Sanctum
     * bearer token.
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => Hash::make($data['password']),
            'country' => $data['country'] ?? null,
            'region' => $data['region'] ?? null,
            'home_lat' => $data['home_lat'] ?? null,
            'home_lng' => $data['home_lng'] ?? null,
            // Stored so the confirmation email + in-app copy match the language
            // the member signed up in; Azerbaijani is the default.
            'locale' => $data['locale'] ?? 'az',
            'terms_accepted_at' => now(),
        ]);

        $user->assignRole(UserRole::Member->value);

        // Fire off the "confirm your email" mail (queued, non-blocking).
        $user->sendEmailVerificationNotification();

        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => UserResource::make($user),
        ], 201);
    }

    /**
     * Pre-check that an email + phone are free, so the multi-step register wizard
     * can block on step 1 instead of only failing at the final submit. Uses the
     * same uniqueness rules and localized messages as register (#4).
     */
    public function checkAvailability(Request $request): JsonResponse
    {
        \Illuminate\Support\Facades\Validator::make($request->only('email', 'phone'), [
            'email' => ['required', 'email:rfc', 'max:160', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:32', 'unique:users,phone'],
        ], [
            'email.unique' => __('auth.email_taken'),
            'phone.unique' => __('auth.phone_taken'),
        ])->validate();

        return response()->json(['available' => true]);
    }

    /**
     * Log a user in and issue a token.
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $data = $request->validated();
        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => [__('auth.failed')],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'email' => [__('auth.suspended')],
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
        return UserResource::make($request->user());
    }

    /**
     * Update the authenticated user's profile.
     */
    public function updateProfile(Request $request): UserResource
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:32', 'unique:users,phone,'.$user->id],
            'avatar_url' => ['nullable', 'string', 'max:2048'],
            'region' => ['nullable', 'string', 'max:120'],
            'country' => ['nullable', 'string', 'size:2'],
            'locale' => ['nullable', 'string', 'max:8'],
            'home_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'home_lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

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
     * Delete (soft-close) the member's own account (#5). Blocked while there is
     * unfinished business — an active booking or escrow still held. Otherwise we
     * anonymize the personal data, deactivate the account and revoke every token,
     * but keep the row so financial history (Payments) stays intact.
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
            'email' => 'deleted_'.$user->id.'@fermachi.deleted',
            'phone' => null,
            'avatar_url' => null,
            'region' => null,
            'home_lat' => null,
            'home_lng' => null,
            'is_active' => false,
            'suspended_at' => now(),
            'password' => Hash::make(Str::random(48)),
        ])->save();

        $user->tokens()->delete();

        return response()->json(['message' => __('auth.account_deleted')]);
    }
}
