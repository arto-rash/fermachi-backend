<?php

namespace App\Rules;

use App\Support\AzPhone;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The number must be an Azerbaijani mobile.
 *
 * This is the front door for the same rule SmsGateway enforces at the back one.
 * Both exist on purpose: this one gives the member a localized error, the
 * gateway makes it impossible to text a foreign number even if a caller forgets
 * to validate.
 */
class AzerbaijaniMobile implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || AzPhone::toAzMobile($value) === null) {
            $fail(__('auth.phone_invalid'));
        }
    }
}
