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
     * The requested category — explicit for open requests, else from the listing.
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
            'location_lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:location_lng'],
            'location_lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:location_lat'],
            'location_address' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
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
