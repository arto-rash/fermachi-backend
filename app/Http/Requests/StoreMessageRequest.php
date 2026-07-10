<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            // Body is optional when an image is attached (image-only message).
            'body' => ['nullable', 'required_without:attachment_url', 'string', 'max:5000'],
            'attachment_url' => ['nullable', 'url', 'max:500'],
        ];
    }
}
