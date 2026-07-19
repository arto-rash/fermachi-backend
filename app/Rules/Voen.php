<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An Azerbaijani VÖEN (taxpayer id) is a 10-digit number.
 *
 * Format only for now: we deliberately do NOT enforce the MOD-11 checksum or an
 * online e-taxes.gov.az lookup yet, so a genuine number is never rejected on a
 * checksum we got wrong. Those stronger checks are a later enhancement.
 */
class Voen implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/^\d{10}$/', $value)) {
            $fail(__('messages.voen_invalid'));
        }
    }
}
