<?php

namespace App\Services\Sms;

/**
 * A transport that can put one SMS on the wire.
 *
 * Drivers are deliberately dumb: they trust what they are handed. Recipient and
 * text are validated once, in SmsGateway, which is the only thing allowed to
 * call them.
 */
interface SmsDriver
{
    /**
     * @param  string  $e164  Canonical +994XXXXXXXXX, already proven AZ mobile.
     * @param  string  $text  Already proven ASCII.
     * @return string Provider transaction id, for delivery reports.
     *
     * @throws Exceptions\SmsSendException
     */
    public function send(string $e164, string $text): string;
}
