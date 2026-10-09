<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An Azerbaijani FIN (personal id code on the ID card): 7 letters and digits.
 * Format only; the admin checks it against the ID card photo.
 */
class Fin implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^[A-Z0-9]{7}$/', strtoupper(trim($value)))) {
            $fail(__('messages.fin_invalid'));
        }
    }
}
