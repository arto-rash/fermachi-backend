<?php

namespace App\Services\Sms;

use App\Services\Sms\Exceptions\SmsSendException;
use App\Support\AzPhone;
use Illuminate\Support\Facades\Http;

/**
 * ATL InfoTech, over their JSON API (index.php?app=json_api_send).
 *
 * ATL offers three APIs: a GET one, this JSON one and an XML bulk one. JSON is
 * the one used because it is the only single-message API that exposes the
 * `unicode` flag, and that flag is the platform's main SMS cost lever.
 *
 * Auth is `key = md5(password)` on every call. Success returns a transId; every
 * failure comes back as HTTP 200 with an `error_code`, so the body is what is
 * checked, not the status.
 */
class AtlSmsDriver implements SmsDriver
{
    /**
     * From "ATL JSON SMS connection". Kept for operator-readable logs – all of
     * them are configuration or account problems, none are retryable.
     */
    private const ERRORS = [
        -11 => 'long sms',
        -12 => 'data is incomplete',
        -13 => 'invalid sender',
        -14 => 'no balance',
        -15 => 'invalid scheduled',
        -16 => 'invalid transId',
        -18 => 'invalid key',
        -20 => 'invalid login',
    ];

    public function __construct(
        private readonly string $endpoint,
        private readonly ?string $login,
        private readonly ?string $password,
        private readonly string $sender,
        private readonly int $timeout,
    ) {}

    public function send(string $e164, string $text): string
    {
        if (blank($this->login) || blank($this->password)) {
            throw new SmsSendException('ATL credentials are not configured (SMS_ATL_LOGIN / SMS_ATL_PASSWORD).');
        }

        $response = Http::timeout($this->timeout)
            ->asJson()
            ->post($this->endpoint.'?app=json_api_send', [
                'login' => $this->login,
                'key' => md5($this->password),
                'sender' => $this->sender,
                'scheduled' => 'NOW',
                'text' => $text,
                'msisdn' => AzPhone::toMsisdn($e164),
                // Never true. UCS-2 would cut a paid segment from 160 to 70
                // characters; SmsGateway guarantees the text is ASCII so this
                // is always safe.
                'unicode' => false,
            ]);

        if ($response->failed()) {
            throw new SmsSendException("ATL returned HTTP {$response->status()}.");
        }

        $body = $response->json() ?? [];

        // Their examples show a stray space in the key (" transId"), so accept both.
        $transId = $body['transId'] ?? $body[' transId'] ?? null;

        if ($transId !== null && $transId !== '') {
            return (string) $transId;
        }

        $code = isset($body['error_code']) ? (int) $body['error_code'] : null;

        throw new SmsSendException(sprintf(
            'ATL refused the message: %s.',
            self::ERRORS[$code] ?? ($body['message'] ?? 'unknown error'),
        ), $code);
    }

    /**
     * Delivery report for a previously sent message (index.php?app=json_api_report).
     * 100 QUEUED, 101 DELIVRD, 102 UNDELIV, 103 EXPIRED, 109 BLACK_LIST.
     * Not used by the OTP flow – a code the member types back is a better
     * delivery signal than a report – but it is what an operator checks when a
     * member says the SMS never arrived.
     */
    public function deliveryStatus(string $transId): ?string
    {
        $response = Http::timeout($this->timeout)
            ->asJson()
            ->post($this->endpoint.'?app=json_api_report', [
                'login' => $this->login,
                'key' => md5((string) $this->password),
                'transid' => $transId,
            ]);

        return $response->json('delivery_status');
    }
}
