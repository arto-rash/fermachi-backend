<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CompleteBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'actual_hectares' => ['nullable', 'numeric', 'min:0'],
            'actual_hours' => ['nullable', 'integer', 'min:0', 'max:240'],
            'quantity' => ['nullable', 'numeric', 'min:0'],
            'final_price' => ['required', 'numeric', 'min:0'],
            'completion_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
