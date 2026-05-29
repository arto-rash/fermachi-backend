<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AcceptBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'tractor_id' => ['required', 'integer', 'exists:tractors,id'],
            'operator_id' => ['nullable', 'integer', 'exists:users,id'],
            'quoted_price' => ['nullable', 'numeric', 'min:0'],
            'scheduled_for' => ['nullable', 'date', 'after:now'],
        ];
    }
}
