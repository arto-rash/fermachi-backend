<?php

namespace App\Services\Sms\Exceptions;

use RuntimeException;

/** The provider accepted the request but refused or failed to send. */
class SmsSendException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $providerCode = null,
    ) {
        parent::__construct($message);
    }
}
