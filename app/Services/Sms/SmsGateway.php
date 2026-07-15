<?php

namespace App\Services\Sms;

use App\Services\Sms\Exceptions\NonAzerbaijaniRecipientException;
use App\Services\Sms\Exceptions\NonGsmTextException;
use App\Support\AzPhone;
use App\Support\SmsText;
use Illuminate\Support\Facades\Log;

/**
 * The only way to send an SMS in Fermachi.
 *
 * Two rules hold for every message the platform will ever send, and they are
 * enforced here rather than at each call site so that no future caller can miss
 * them:
 *
 *  1. The recipient is an Azerbaijani mobile. Anything else throws before a
 *     driver – and therefore before the network, and before any spend – is
 *     reached.
 *  2. The text is ASCII. A single "ə" would force UCS-2 and cut a paid segment
 *     from 160 characters to 70.
 *
 * Both throw rather than skip: a silently dropped OTP is worse than a loud 500,
 * and both conditions are bugs, not user input (validation happens upstream).
 */
class SmsGateway
{
    public function __construct(private readonly SmsDriver $driver) {}

    /**
     * @param  string|null  $phone  Any shape; normalized here.
     * @return string Provider transaction id.
     *
     * @throws NonAzerbaijaniRecipientException
     * @throws NonGsmTextException
     * @throws Exceptions\SmsSendException
     */
    public function send(?string $phone, string $text): string
    {
        $e164 = AzPhone::toAzMobile($phone);

        if ($e164 === null) {
            throw new NonAzerbaijaniRecipientException($phone);
        }

        $ascii = SmsText::toAscii($text);

        if (! SmsText::isAscii($ascii)) {
            throw new NonGsmTextException($text);
        }

        $transId = $this->driver->send($e164, $ascii);

        // Never log the body: OTP codes are secrets. The transaction id is what
        // a delivery report is looked up by.
        Log::info('sms.sent', [
            'to' => $this->mask($e164),
            'chars' => strlen($ascii),
            'trans_id' => $transId,
        ]);

        return $transId;
    }

    /** +994501234567 -> +99450****567, so logs stay useful but not personal. */
    private function mask(string $e164): string
    {
        return substr($e164, 0, 6).str_repeat('*', 4).substr($e164, -3);
    }
}
