<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Optional new terms for a relisted lot; anything omitted repeats the last run. */
class RelistAuctionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $maxDays = (int) config('marketplace.auction.max_schedule_days', 30);

        return [
            'starting_price' => [
                'nullable', 'integer',
                'min:'.(int) config('marketplace.auction.min_starting_price', 5),
                'max:'.(int) config('marketplace.auction.max_amount', 9_999_999),
            ],
            'reserve_price' => ['nullable', 'integer', 'gte:starting_price'],
            'duration_days' => ['nullable', 'integer', Rule::in((array) config('marketplace.auction.durations', [3, 5, 7, 10, 14]))],
            'scheduled_start_at' => ['nullable', 'date', 'after:now', "before:+{$maxDays} days"],
        ];
    }
}
