<?php

namespace App\Services\Sms;

use App\Models\PhoneVerification;
use App\Services\Sms\Exceptions\SmsSendException;
use App\Support\AzPhone;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Issues and checks the one-time codes that prove a phone number.
 *
 * Every limit here is a spending limit as much as a security one: one code is
 * one paid SMS, so the service never sends to a number that cannot use the code
 * (taken at registration, unknown at reset), never faster than the cooldown, and
 * never more than a few times a day per number.
 *
 * Sends are synchronous on purpose. Queueing an OTP behind Horizon would mean a
 * backlog silently becomes a broken signup, and the member is sitting on the
 * screen waiting for it. It is one HTTP call with a short timeout, and a failure
 * needs to reach the member as an error they can retry.
 */
class OtpService
{
    public function __construct(private readonly SmsGateway $gateway) {}

    /**
     * Send a fresh code to a number. The caller has already decided the number
     * is allowed to receive one (free for register, known for reset).
     *
     * @return array{expires_in: int, resend_in: int}
     *
     * @throws ValidationException on cooldown / rate limits or a send failure
     */
    public function send(string $e164, string $purpose, ?string $ip = null): array
    {
        // The designated test number skips the spend/rate limits, gets a fixed
        // code, and is never actually texted — so registration can be exercised
        // over and over without a unit or a real SMS.
        $isTest = AzPhone::isTestPhone($e164);

        if (! $isTest) {
            $this->assertWithinLimits($e164, $purpose);
        }

        $code = $isTest ? (string) config('sms.test_code', '000000') : $this->generateCode();

        // Only the newest code for a number should ever work.
        PhoneVerification::for($e164, $purpose)->live()->update(['consumed_at' => now()]);

        PhoneVerification::create([
            'phone' => $e164,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addSeconds($this->ttl()),
            'ip' => $ip,
        ]);

        if (! $isTest) {
            try {
                $this->gateway->send($e164, $this->message($code));
            } catch (SmsSendException $e) {
                // The provider is down or misconfigured; that is ours, not theirs.
                Log::error('otp.send_failed', ['purpose' => $purpose, 'error' => $e->getMessage()]);

                throw ValidationException::withMessages(['phone' => [__('auth.sms_failed')]]);
            }
        }

        return [
            'expires_in' => $this->ttl(),
            'resend_in' => (int) config('sms.otp.resend_cooldown', 60),
        ];
    }

    /**
     * Check a code and, if it is right, hand back a short-lived token proving
     * this phone was verified for this purpose.
     *
     * @throws ValidationException
     */
    public function verify(string $e164, string $code, string $purpose): string
    {
        $row = PhoneVerification::for($e164, $purpose)
            ->live()
            ->latest('id')
            ->first();

        if (! $row) {
            // Covers "never asked for one" and "it already expired" alike; the
            // member's next move is the same either way.
            throw ValidationException::withMessages(['code' => [__('auth.otp_expired')]]);
        }

        if ($row->attempts >= (int) config('sms.otp.max_attempts', 5)) {
            $row->update(['consumed_at' => now()]);

            throw ValidationException::withMessages(['code' => [__('auth.otp_too_many')]]);
        }

        $row->increment('attempts');

        if (! Hash::check($code, $row->code_hash)) {
            throw ValidationException::withMessages(['code' => [__('auth.otp_invalid')]]);
        }

        $token = Str::random(64);

        $row->update([
            'verified_at' => now(),
            'token' => $token,
            'token_expires_at' => now()->addSeconds((int) config('sms.otp.token_ttl', 900)),
        ]);

        return $token;
    }

    /**
     * Spend a token from verify(). Single use: the row is consumed, so a replay
     * cannot register a second account or reset a password twice.
     */
    public function consumeToken(?string $token, string $e164, string $purpose): bool
    {
        if (blank($token)) {
            return false;
        }

        $row = PhoneVerification::where('token', $token)
            ->for($e164, $purpose)
            ->first();

        if (! $row || ! $row->hasLiveToken()) {
            return false;
        }

        $row->update(['consumed_at' => now()]);

        return true;
    }

    /** The SMS itself. */
    private function message(string $code): string
    {
        // Deliberately not a translatable string. Every recipient is an
        // Azerbaijani number, and a translator adding "təsdiq" instead of
        // "tesdiq" would push the message to UCS-2 and double the cost of every
        // SMS the platform sends. ASCII, one 160-character GSM-7 segment, one
        // paid unit. Plain "<label>: <code>" also lets iOS autofill the code.
        return "Fermachi tesdiq kodu: {$code}";
    }

    private function generateCode(): string
    {
        $length = (int) config('sms.otp.length', 6);

        return str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
    }

    private function ttl(): int
    {
        return (int) config('sms.otp.ttl', 300);
    }

    /** @throws ValidationException */
    private function assertWithinLimits(string $e164, string $purpose): void
    {
        $last = PhoneVerification::for($e164, $purpose)->latest('id')->first();

        if ($last) {
            $cooldown = (int) config('sms.otp.resend_cooldown', 60);
            // Carbon 3 returns a float here, and "in 59.567852 seconds" is not
            // something to show a member. Floor it so the countdown they are
            // told is never shorter than the one actually enforced.
            $elapsed = (int) floor($last->created_at->diffInSeconds(now()));

            if ($elapsed < $cooldown) {
                throw ValidationException::withMessages([
                    'phone' => [__('auth.otp_cooldown', ['seconds' => $cooldown - $elapsed])],
                ]);
            }
        }

        $perHour = PhoneVerification::for($e164, $purpose)
            ->where('created_at', '>=', now()->subHour())
            ->count();

        if ($perHour >= (int) config('sms.otp.max_sends_per_hour', 3)) {
            throw ValidationException::withMessages([
                'phone' => [__('auth.otp_daily_limit')],
            ]);
        }

        // Counted across every purpose: the cap is on what one number can cost.
        $perDay = PhoneVerification::where('phone', $e164)
            ->where('created_at', '>=', now()->subDay())
            ->count();

        if ($perDay >= (int) config('sms.otp.max_sends_per_day', 5)) {
            throw ValidationException::withMessages([
                'phone' => [__('auth.otp_daily_limit')],
            ]);
        }
    }

    /** Normalized AZ mobile, or null. Convenience for the controllers. */
    public function toAzMobile(?string $phone): ?string
    {
        return AzPhone::toAzMobile($phone);
    }
}
