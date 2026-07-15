<?php

namespace App\Http\Requests;

use App\Support\AzPhone;
use Illuminate\Foundation\Http\FormRequest;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Match however the member typed it against the canonical stored form. */
    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge([
                'phone' => AzPhone::normalize($this->input('phone')) ?? $this->input('phone'),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            // Deliberately not checked against AzerbaijaniMobile: at sign-in a
            // number that could never exist and a number that simply is not
            // registered should look identical, or the error message tells an
            // attacker which numbers have accounts.
            'phone' => ['required', 'string', 'max:32'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ];
    }
}
