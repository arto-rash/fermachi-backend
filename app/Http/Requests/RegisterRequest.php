<?php

namespace App\Http\Requests;

use App\Rules\AzerbaijaniMobile;
use App\Support\AzPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Canonicalize the number before anything looks at it, so `unique` compares
     * against the same shape the column stores and the controller never has to
     * think about "+994 50 123 45 67" vs "0501234567".
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            // Keep the raw value when it cannot be normalized, so the member
            // gets "enter an Azerbaijani mobile" rather than "required".
            $this->merge([
                'phone' => AzPhone::normalize($this->input('phone')) ?? $this->input('phone'),
            ]);
        }
    }

    public function rules(): array
    {
        // Identity. Proven by otp_token before the account is created. The
        // designated test number skips uniqueness so it can be re-registered
        // repeatedly (register anonymizes the prior account with it).
        $phoneRules = ['required', 'string', new AzerbaijaniMobile];
        if (! AzPhone::isTestPhone($this->input('phone'))) {
            $phoneRules[] = 'unique:users,phone';
        }

        return [
            // Ad and soyad: ops need full names, and people stop at the first.
            'name' => ['required', 'string', 'max:120', self::fullName(...)],
            'phone' => $phoneRules,
            'otp_token' => ['required', 'string'],
            // An optional contact detail, not identity: members may add one
            // later from their profile, and most never will.
            'email' => ['nullable', 'email:rfc', 'max:160', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'country' => ['nullable', 'string', 'size:2'],
            'region' => ['nullable', 'string', 'max:100'],
            'home_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'home_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'locale' => ['nullable', 'in:az,en,ru'],
            // How the member self-identifies (fermer / təchizatçı). Both optional
            // here; the wizard requires at least one but the account is valid
            // with neither. The seller profile itself is created separately.
            'is_farmer' => ['sometimes', 'boolean'],
            'is_seller' => ['sometimes', 'boolean'],
            // Tractor side: chosen here, approved by an admin once the owner's
            // company or the operator's licence is submitted.
            'is_tractor_owner' => ['sometimes', 'boolean'],
            'is_operator' => ['sometimes', 'boolean'],
            // The member must actively accept the Terms of Service + Privacy
            // Policy; the clients gate the submit and send this true.
            'accept_terms' => ['accepted'],
        ];
    }

    /** @return array<string, string> */
    /** A first name and a surname: at least two words. */
    public static function fullName(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! preg_match('/\S+\s+\S+/u', trim((string) $value))) {
            $fail(__('messages.full_name_required'));
        }
    }

    public function messages(): array
    {
        // Localized via the X-Locale header (SetLocale middleware).
        return [
            'email.unique' => __('auth.email_taken'),
            'phone.unique' => __('auth.phone_taken'),
        ];
    }
}
