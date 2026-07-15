<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PhoneVerification;
use App\Models\User;
use App\Rules\AzerbaijaniMobile;
use App\Services\Sms\OtpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * @group Authentication
 *
 * Password reset over SMS.
 *
 * An account is a phone number and a password, and the email is optional, so an
 * SMS code is the only recovery path that works for every member. Requesting the
 * code is OtpController@request with purpose=password_reset; this finishes the
 * job with the token that produced.
 */
class PasswordResetController extends Controller
{
    public function __construct(private readonly OtpService $otp) {}

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', new AzerbaijaniMobile],
            'otp_token' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);

        $phone = $this->otp->toAzMobile($data['phone']);

        if (! $this->otp->consumeToken($data['otp_token'], $phone, PhoneVerification::PURPOSE_PASSWORD_RESET)) {
            throw ValidationException::withMessages(['otp_token' => [__('auth.otp_token_invalid')]]);
        }

        $user = User::where('phone', $phone)->first();

        if (! $user) {
            throw ValidationException::withMessages(['phone' => [__('auth.failed')]]);
        }

        $user->forceFill([
            'password' => Hash::make($data['password']),
            // Answering the code re-proves the number.
            'phone_verified_at' => $user->phone_verified_at ?? now(),
        ])->save();

        // Whoever prompted the reset may not be the one holding the old
        // sessions. Drop them all and make everyone sign in again.
        $user->tokens()->delete();

        return response()->json(['message' => __('auth.password_reset_done')]);
    }
}
