<?php

namespace App\Http\Requests;

use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\PriceUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreListingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'type' => ['required', Rule::in(ListingType::values())],
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', Rule::in(ListingStatus::values())],

            'price' => ['nullable', 'numeric', 'min:0'],
            'price_unit' => ['nullable', Rule::in(PriceUnit::values())],
            'currency' => ['nullable', 'string', 'size:3'],

            'current_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'current_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'service_radius_km' => ['nullable', 'numeric', 'between:1,500'],

            'quantity_available' => ['nullable', 'numeric', 'min:0'],
            'unit' => ['nullable', 'string', 'max:32'],

            // Legacy single image kept for back-compat; `photo_urls` is the array
            // the controller stores (and mirrors photos[0] into photo_url).
            'photo_url' => ['nullable', 'string', 'max:2048'],
            'photo_urls' => ['nullable', 'array', 'max:8'],
            'photo_urls.*' => ['string', 'max:2048'],
            // Optional single product video (already-uploaded hosted URL).
            'video_url' => ['nullable', 'string', 'max:2048'],

            'attributes' => ['nullable', 'array'],
        ];
    }
}
