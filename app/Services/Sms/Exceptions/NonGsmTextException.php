<?php

namespace App\Services\Sms\Exceptions;

use App\Support\SmsText;
use LogicException;

/**
 * Message text could not be reduced to ASCII, so sending it would silently
 * switch the message to UCS-2 and roughly double its cost. Refuse instead: SMS
 * copy is written in ASCII on purpose (see SmsText).
 */
class NonGsmTextException extends LogicException
{
    public function __construct(public readonly string $text)
    {
        parent::__construct(sprintf(
            'Refusing to send SMS text containing non-GSM-7 characters [%s]: it would force UCS-2 encoding and halve the characters per paid segment. Write the copy in ASCII.',
            implode(' ', SmsText::offendingCharacters($text)),
        ));
    }
}
