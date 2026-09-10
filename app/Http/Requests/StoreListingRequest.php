<?php

namespace App\Http\Requests;

use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\PriceUnit;
use App\Enums\SaleMode;
use Illuminate\Contracts\Validation\Validator;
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

            // Sold to the highest bidder instead of at the listed price. The
            // auction block is required in that mode; see FLOWS.md → Hərrac.
            'sale_mode' => ['nullable', Rule::in(SaleMode::values())],
            'auction' => ['nullable', 'array', 'required_if:sale_mode,'.SaleMode::Auction->value],
            'auction.starting_price' => [
                'required_with:auction', 'integer',
                'min:'.(int) config('marketplace.auction.min_starting_price', 5),
                'max:'.(int) config('marketplace.auction.max_amount', 9_999_999),
            ],
            'auction.reserve_price' => ['nullable', 'integer', 'gte:auction.starting_price'],
            'auction.duration_days' => [
                'required_with:auction', 'integer',
                Rule::in((array) config('marketplace.auction.durations', [3, 5, 7, 10, 14])),
            ],
            'auction.scheduled_start_at' => [
                'nullable', 'date', 'after:now',
                'before:+'.(int) config('marketplace.auction.max_schedule_days', 30).' days',
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // Only goods can be auctioned: a lot changes hands, a rental or a
            // service does not.
            if ($this->input('sale_mode') === SaleMode::Auction->value
                && $this->input('type') !== ListingType::Goods->value) {
                $validator->errors()->add('sale_mode', 'Only goods can be sold by auction.');
            }
        });
    }
}
