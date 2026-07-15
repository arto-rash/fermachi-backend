<?php

namespace App\Services\Sms\Exceptions;

use LogicException;

/**
 * Someone tried to text a number that is not an Azerbaijani mobile.
 *
 * This is a bug, not a user error: callers validate the number long before the
 * gateway sees it. It is a LogicException so it surfaces loudly in tests and
 * logs instead of being swallowed as an expected failure.
 */
class NonAzerbaijaniRecipientException extends LogicException
{
    public function __construct(public readonly ?string $recipient)
    {
        parent::__construct(sprintf(
            'Refusing to send an SMS to [%s]: Fermachi only texts Azerbaijani mobiles (+994, prefixes %s).',
            $recipient ?? 'null',
            implode('/', (array) config('sms.allowed_mobile_prefixes', [])),
        ));
    }
}
