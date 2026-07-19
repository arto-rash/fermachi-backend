<?php

namespace App\Http\Requests;

use App\Rules\Voen;
use Illuminate\Foundation\Http\FormRequest;

class StoreSellerProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'business_name' => ['required', 'string', 'max:160'],
            // Optional at signup, but the first Goods sale is gated on it.
            'voen' => ['nullable', new Voen],
            // Top-level Goods categories the supplier sells in.
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['integer', 'exists:categories,id'],
        ];
    }
}
