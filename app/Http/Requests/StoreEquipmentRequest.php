<?php

namespace App\Http\Requests;

use App\Models\Category;
use App\Support\Documents;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Used for both creating and updating equipment. `category_id` is the equipment
 * type (a rental category) – omit it and pass `type_other` for "Other".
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
        $creating = $this->isMethod('post');

        return self::fieldRules() + [
            // The tractor's registration document, uploaded first through
            // uploads/document (private disk). Required for a new tractor;
            // changing it sends the tractor back for review.
            'texpasport' => [
                $creating && self::isTractorType($this->input('category_id')) ? 'required' : 'nullable',
                'string', 'max:512', 'starts_with:'.Documents::prefixFor($this->user()),
            ],
            // Its back side. The apps ask for it; not required here yet so
            // store builds that only send the front keep working.
            'texpasport_back' => ['nullable', 'string', 'max:512', 'starts_with:'.Documents::prefixFor($this->user())],
        ];
    }

    public static function isTractorType(mixed $categoryId): bool
    {
        return is_numeric($categoryId) && Category::whereKey((int) $categoryId)->value('slug') === 'tractor';
    }

    /**
     * Everything but the texpasport, shared with the admin edit
     * (AdminEquipmentController), which can't change the document.
     *
     * @return array<string, mixed>
     */
    public static function fieldRules(): array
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
            // Tractor details (FLOWS.md "Traktor işi").
            'make' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'year' => ['nullable', 'integer', 'between:1950,'.((int) date('Y') + 1)],
            'horsepower' => ['nullable', 'integer', 'between:5,2000'],
            'plate_number' => ['nullable', 'string', 'max:32'],
            'photos' => ['nullable', 'array', 'max:8'],
            'photos.*' => ['string', 'max:2048'],
            'base_lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:base_lng'],
            'base_lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:base_lat'],
            'service_radius_km' => ['nullable', 'integer', 'between:1,500'],
            'ha_per_day' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            // The works this machine does, each with its own rate and pace.
            // Replaces function_ids when sent.
            'services' => ['nullable', 'array'],
            'services.*.category_id' => ['required', 'integer', 'exists:categories,id'],
            'services.*.price_per_ha' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'services.*.ha_per_day' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['texpasport.required' => __('messages.texpasport_required')];
    }
}
