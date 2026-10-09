<?php

namespace App\Http\Requests;

use App\Enums\ListingStatus;
use App\Enums\ListingType;
use App\Enums\LotGrade;
use App\Enums\PriceUnit;
use App\Enums\SaleMode;
use App\Support\Cities;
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

            // Slug from config/cities.php. Naming the place is enough: a
            // located listing is pinned at the town centre when no point is
            // given (see Listing::syncCityAndCoordinates).
            'city' => ['nullable', 'string', Rule::in(Cities::slugs())],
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
            // The uncropped source behind each photo, so a crop stays undoable.
            'photo_originals' => ['nullable', 'array', 'max:8'],
            'photo_originals.*' => ['string', 'max:2048'],
            // Optional single product video (already-uploaded hosted URL).
            'video_url' => ['nullable', 'string', 'max:2048'],

            'attributes' => ['nullable', 'array'],
            // What a buyer who cannot come and look is actually buying. Free
            // for any listing, expected on an auction lot.
            'attributes.make' => ['nullable', 'string', 'max:80'],
            'attributes.model' => ['nullable', 'string', 'max:80'],
            'attributes.year' => ['nullable', 'integer', 'between:1950,'.(now()->year + 1)],
            'attributes.hours' => ['nullable', 'integer', 'between:0,200000'],
            'attributes.serial_number' => ['nullable', 'string', 'max:64'],
            'attributes.maintenance_history' => ['nullable', 'string', 'max:4000'],
            'attributes.condition' => ['nullable', 'array'],
            'attributes.condition.*' => ['nullable', Rule::in((array) config('marketplace.auction.condition_ratings', []))],

            // Sold to the highest bidder instead of at the listed price. The
            // auction block is required in that mode; see FLOWS.md → Hərrac.
            // HƏRRAC (disabled): only fixed-price listings for now. To bring
            // auctions back, restore: Rule::in(SaleMode::values())
            'sale_mode' => ['nullable', Rule::in([SaleMode::Fixed->value])],
            // reparable | parts | scrap. Three different markets, so a lot
            // says which one it is in rather than leaving it to the photos.
            'lot_grade' => ['nullable', Rule::in(LotGrade::values()), 'required_if:sale_mode,'.SaleMode::Auction->value],
            'auction' => ['nullable', 'array', 'required_if:sale_mode,'.SaleMode::Auction->value],
            'auction.starting_price' => [
                'required_with:auction', 'integer',
                'min:'.(int) config('marketplace.auction.min_starting_price', 5),
                'max:'.(int) config('marketplace.auction.max_amount', 9_999_999),
            ],
            'auction.reserve_price' => ['nullable', 'integer', 'gte:auction.starting_price'],
            // Take-it-now price, offered until somebody bids.
            'auction.buy_now_price' => ['nullable', 'integer', 'gt:auction.starting_price'],
            // File the lot into a dated sale; it then closes when the sale does.
            'auction.event_id' => ['nullable', 'integer', 'exists:auction_events,id'],
            // A lot in a sale takes the sale's closing date, so its own
            // duration is only asked for when it stands alone.
            'auction.duration_days' => [
                'nullable', 'integer',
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

            // A standalone lot needs its own run length; one in a sale does not.
            if ($this->input('sale_mode') === SaleMode::Auction->value
                && ! $this->filled('auction.event_id')
                && ! $this->filled('auction.duration_days')) {
                $validator->errors()->add('auction.duration_days', 'Pick how long the lot runs, or file it into a sale.');
            }

            // The condition report only rates the components buyers are told about.
            $allowed = (array) config('marketplace.auction.condition_components', []);
            foreach (array_keys((array) $this->input('attributes.condition', [])) as $component) {
                if (! in_array($component, $allowed, true)) {
                    $validator->errors()->add("attributes.condition.{$component}", 'Unknown component.');
                }
            }
        });
    }
}
