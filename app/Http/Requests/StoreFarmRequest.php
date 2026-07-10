<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreFarmRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'max:120'],
            'country' => ['nullable', 'string', 'size:2'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'size_hectares' => ['nullable', 'numeric', 'min:0.1'],
            'boundary' => ['nullable', 'array'], // GeoJSON Polygon geometry
            'primary_crop' => ['nullable', 'string', 'max:80'],
            'soil_type' => ['nullable', 'string', 'max:80'],
            'notes' => ['nullable', 'string'],
            // Production sectors this farm operates in (registration wizard).
            'sector_ids' => ['nullable', 'array'],
            'sector_ids.*' => ['integer', 'exists:sectors,id'],
        ];
    }
}
