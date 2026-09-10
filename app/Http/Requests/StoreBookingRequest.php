<?php

namespace App\Http\Requests;

use App\Enums\ListingType;
use App\Models\Category;
use App\Models\Listing;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBookingRequest extends FormRequest
{
    protected ?Listing $listing = null;

    protected ?Category $category = null;

    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * The listing being booked/ordered directly, memoized. Null for open requests.
     */
    public function listing(): ?Listing
    {
        if ($this->listing === null && $this->filled('listing_id')) {
            $this->listing = Listing::find($this->input('listing_id'));
        }

        return $this->listing;
    }

    /**
     * The requested category – explicit for open requests, else from the listing.
     */
    public function category(): ?Category
    {
        if ($this->category === null) {
            if ($this->filled('category_id')) {
                $this->category = Category::find($this->input('category_id'));
            } elseif ($listing = $this->listing()) {
                $this->category = $listing->category;
            }
        }

        return $this->category;
    }

    public function rules(): array
    {
        return [
            // Either book a specific listing OR post an open request for a category.
            'listing_id' => ['nullable', 'integer', 'exists:listings,id'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'farm_id' => [
                'nullable', 'integer',
                Rule::exists('farms', 'id')->where(fn ($q) => $q->where('user_id', $this->user()->id)),
            ],
            'scheduled_for' => ['nullable', 'date', 'after:now'],
            'estimated_hectares' => ['nullable', 'numeric', 'min:0.1'],
            'estimated_hours' => ['nullable', 'integer', 'min:1', 'max:240'],
            'quantity' => ['nullable', 'numeric', 'min:0.01'],
            // Goods only: how the goods reach the buyer.
            'delivery_method' => ['nullable', 'string', Rule::in(['pickup', 'seller_delivery', 'platform'])],
            'location_lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:location_lng'],
            'location_lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:location_lat'],
            'location_address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // Admins can browse the marketplace but cannot place bookings or orders.
            if ($this->user()->isAdmin()) {
                $validator->errors()->add('listing_id', 'Admins cannot place bookings or orders.');

                return;
            }

            if (! $this->filled('listing_id') && ! $this->filled('category_id')) {
                $validator->errors()->add('listing_id', 'Provide a listing to book, or a category for an open request.');

                return;
            }

            $listing = $this->listing();

            // ---- Direct booking against a specific listing ----
            if ($this->filled('listing_id')) {
                if (! $listing) {
                    return; // the `exists` rule reports a missing listing
                }

                // Imported partner listings are referral-only: they carry no
                // Fermachi seller, price or stock we control, so nothing can be
                // transacted against them. Clients link out instead.
                if ($listing->isExternal()) {
                    $validator->errors()->add('listing_id', 'This listing is sold on a partner site and cannot be ordered through Fermachi.');

                    return;
                }

                // A lot is sold to the highest bidder, never ordered outright.
                if ($listing->isAuction()) {
                    $validator->errors()->add('listing_id', __('messages.auction_direct_order'));

                    return;
                }

                // Unified accounts: you cannot transact against your own listing.
                if ($listing->provider_id === $this->user()->id) {
                    $validator->errors()->add('listing_id', 'You cannot book or buy your own listing.');

                    return;
                }

                $this->validateForType($validator, $listing->type);

                return;
            }

            // ---- Open request for a category (no listing yet) ----
            $category = $this->category();
            if (! $category) {
                return;
            }

            $this->validateForType($validator, $category->type);
        });
    }

    /**
     * Goods need a quantity; scheduled (rental/service) work needs a date and a place.
     */
    protected function validateForType(Validator $validator, ListingType $type): void
    {
        if ($type === ListingType::Goods) {
            if (! $this->filled('quantity')) {
                $validator->errors()->add('quantity', 'Quantity is required for goods.');
            }

            // Delivery rules: platform transport isn't live yet; seller delivery
            // needs a destination (a farm or dropped pin).
            if ($this->input('delivery_method') === 'platform') {
                $validator->errors()->add('delivery_method', 'Platform transportation is coming soon – choose pickup or seller delivery for now.');
            }
            if ($this->input('delivery_method') === 'seller_delivery'
                && ! $this->filled('farm_id')
                && ! ($this->filled('location_lat') && $this->filled('location_lng'))) {
                $validator->errors()->add('delivery_method', 'Provide a delivery destination (a farm or a location).');
            }

            // No overselling: an order can't exceed the listing's tracked stock.
            $listing = $this->listing();
            if ($listing
                && $listing->quantity_available !== null
                && $this->filled('quantity')
                && (float) $this->input('quantity') > (float) $listing->quantity_available) {
                $validator->errors()->add(
                    'quantity',
                    "Only {$listing->quantity_available} {$listing->unit} available.",
                );
            }

            return;
        }

        if (! $this->filled('scheduled_for')) {
            $validator->errors()->add('scheduled_for', 'A scheduled date is required.');
        }

        if ($type->requiresLocation()
            && ! $this->filled('farm_id')
            && ! ($this->filled('location_lat') && $this->filled('location_lng'))) {
            $validator->errors()->add('location', 'Provide a farm or a job location (lat/lng).');
        }
    }
}
