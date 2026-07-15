<?php

namespace App\Services\Sms;

/**
 * Records sends in memory instead of making them. The test-suite driver
 * (SMS_DRIVER=array in phpunit.xml).
 *
 * Assertions lean on the fact that SmsGateway rejects bad recipients and bad
 * text *before* reaching a driver, so "the driver was never called" is the
 * proof that nothing could have been billed or delivered.
 */
class ArraySmsDriver implements SmsDriver
{
    /** @var list<array{to: string, text: string, trans_id: string}> */
    public array $sent = [];

    public function send(string $e164, string $text): string
    {
        $transId = (string) (900000000 + count($this->sent));

        $this->sent[] = ['to' => $e164, 'text' => $text, 'trans_id' => $transId];

        return $transId;
    }

    /** @return array{to: string, text: string, trans_id: string}|null */
    public function last(): ?array
    {
        return $this->sent === [] ? null : $this->sent[array_key_last($this->sent)];
    }

    public function count(): int
    {
        return count($this->sent);
    }

    public function flush(): void
    {
        $this->sent = [];
    }
}
