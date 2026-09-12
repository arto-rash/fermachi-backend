<?php

namespace App\Http\Requests;

/**
 * An admin posting a listing for somebody else. Every rule the member form
 * obeys applies here too (including withValidator's cross-field checks, which
 * are inherited); the only addition is who the seller is.
 *
 * `provider_id` deliberately lives here and not on StoreListingRequest: on the
 * shared request a member could send it and post under another name.
 */
class AdminStoreListingRequest extends StoreListingRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    public function rules(): array
    {
        return parent::rules() + [
            // Omitted means Fermachi's own house account.
            'provider_id' => ['nullable', 'integer', 'exists:users,id'],
        ];
    }
}
