<?php

namespace App\Http\Requests;

use App\Enums\TractorStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTractorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:80'],
            'make' => ['required', 'string', 'max:80'],
            'model' => ['required', 'string', 'max:80'],
            'year' => ['nullable', 'integer', 'between:1950,2100'],
            'horsepower' => ['nullable', 'integer', 'between:10,800'],
            'registration_number' => ['nullable', 'string', 'max:32', 'unique:tractors,registration_number'],
            'status' => ['nullable', Rule::in(TractorStatus::values())],
            'hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'daily_rate' => ['nullable', 'numeric', 'min:0'],
            'per_hectare_rate' => ['nullable', 'numeric', 'min:0'],
            'current_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'current_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'service_radius_km' => ['nullable', 'numeric', 'between:1,500'],
            'operator_id' => ['nullable', 'integer', 'exists:users,id'],
            'description' => ['nullable', 'string'],
            'implements' => ['nullable', 'array'],
            'implements.*' => ['integer', 'exists:implements,id'],
            'services' => ['nullable', 'array'],
            'services.*' => ['integer', 'exists:services,id'],
        ];
    }
}
