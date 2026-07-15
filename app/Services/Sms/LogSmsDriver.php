<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/**
 * Writes the message to the log and sends nothing.
 *
 * The default driver, so local development and staging never spend a unit, and
 * the OTP is readable in storage/logs/laravel.log while testing the flow:
 *
 *   tail -f storage/logs/laravel.log | grep sms.fake
 *
 * This is the one place the message body is logged, which is exactly why it must
 * never be the driver in production.
 */
class LogSmsDriver implements SmsDriver
{
    public function send(string $e164, string $text): string
    {
        $transId = (string) random_int(100000000, 999999999);

        Log::info('sms.fake', [
            'to' => $e164,
            'text' => $text,
            'trans_id' => $transId,
        ]);

        return $transId;
    }
}
