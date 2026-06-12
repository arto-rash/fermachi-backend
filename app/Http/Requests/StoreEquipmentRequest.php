<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Used for both creating and updating equipment. `category_id` is the equipment
 * type (a rental category) — omit it and pass `type_other` for "Other".
 * `function_ids` are the service categories the machine can perform.
 */
class StoreEquipmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'type_other' => ['nullable', 'string', 'max:80'],
            'function_ids' => ['nullable', 'array'],
            'function_ids.*' => ['integer', 'exists:categories,id'],
            'tracking_status' => ['nullable', 'string', Rule::in(['coming_soon', 'manual', 'live'])],
            'last_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'last_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
