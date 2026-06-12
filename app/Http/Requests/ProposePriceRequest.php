<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ProposePriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * A proposal must change something: a price, a new time, a delivery fee,
     * or any combination.
     */
    public function rules(): array
    {
        return [
            'price' => ['required_without_all:scheduled_for,delivery_fee', 'nullable', 'numeric', 'min:0.01', 'max:9999999'],
            'scheduled_for' => ['required_without_all:price,delivery_fee', 'nullable', 'date', 'after:now'],
            'delivery_fee' => ['required_without_all:price,scheduled_for', 'nullable', 'numeric', 'min:0', 'max:999999'],
        ];
    }
}
