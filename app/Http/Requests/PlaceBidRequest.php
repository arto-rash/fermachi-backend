<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class PlaceBidRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            // The most the bidder will pay, in whole manat. The engine bids the
            // minimum needed to lead and answers challengers up to this.
            'max_amount' => [
                'required', 'integer',
                'min:'.(int) config('marketplace.auction.min_starting_price', 5),
                'max:'.(int) config('marketplace.auction.max_amount', 9_999_999),
            ],
        ];
    }
}
