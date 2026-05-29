<?php

namespace App\Http\Requests;

use App\Models\Farm;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBookingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isFarmer() ?? false;
    }

    public function rules(): array
    {
        return [
            'farm_id' => [
                'required', 'integer',
                Rule::exists('farms', 'id')->where(fn ($q) => $q->where('user_id', $this->user()->id)),
            ],
            'service_id' => ['required', 'integer', 'exists:services,id'],
            'tractor_id' => ['nullable', 'integer', 'exists:tractors,id'],
            'implement_id' => ['nullable', 'integer', 'exists:implements,id'],
            'scheduled_for' => ['required', 'date', 'after:now'],
            'estimated_hectares' => ['nullable', 'numeric', 'min:0.1'],
            'estimated_hours' => ['nullable', 'integer', 'min:1', 'max:240'],
            'pickup_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'pickup_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
