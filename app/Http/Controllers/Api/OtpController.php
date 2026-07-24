<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PhoneVerification;
use App\Models\User;
use App\Rules\AzerbaijaniMobile;
use App\Services\Sms\OtpService;
use App\Support\AzPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * @group Authentication
 *
 * One-time codes over SMS. Used twice in the product: confirming a phone number
 * during registration, and proving one before a password reset. Never for
 * signing in – an OTP per login would be a paid SMS per login.
 */
class OtpController extends Controller
{
    public function __construct(private readonly OtpService $otp) {}

    /**
     * Send a code to a phone number.
     *
     * The number is checked against the account table first so a code is only
     * ever sent where it can actually be used: the number must be free to
     * register, and known to reset. Both save a paid SMS on the common typo.
     */
    public function request(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', new AzerbaijaniMobile],
            'purpose' => ['required', 'in:register,password_reset'],
        ]);

        $phone = $this->otp->toAzMobile($data['phone']);
        $exists = User::where('phone', $phone)->exists();

        if ($data['purpose'] === PhoneVerification::PURPOSE_REGISTER) {
            // The test number is allowed to re-register even while an account
            // exists (register anonymizes the old one), so don't block it here.
            if ($exists && ! AzPhone::isTestPhone($phone)) {
                throw ValidationException::withMessages(['phone' => [__('auth.phone_taken')]]);
            }
        } elseif (! $exists) {
            // Reset for a number with no account. Say nothing and send nothing:
            // a different answer here would turn this endpoint into a way to
            // enumerate who is registered, and would spend a unit doing it.
            return response()->json([
                'sent' => true,
                'expires_in' => (int) config('sms.otp.ttl'),
                'resend_in' => (int) config('sms.otp.resend_cooldown'),
            ]);
        }

        $result = $this->otp->send($phone, $data['purpose'], $request->ip());

        return response()->json(['sent' => true] + $result);
    }

    /**
     * Check a code. Returns a short-lived token to hand to register or reset.
     */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'phone' => ['required', 'string', new AzerbaijaniMobile],
            'code' => ['required', 'string'],
            'purpose' => ['required', 'in:register,password_reset'],
        ]);

        $token = $this->otp->verify(
            $this->otp->toAzMobile($data['phone']),
            $data['code'],
            $data['purpose'],
        );

        return response()->json([
            'token' => $token,
            'expires_in' => (int) config('sms.otp.token_ttl'),
        ]);
    }
}
