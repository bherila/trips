<?php

namespace App\Http\Requests;

/**
 * Without both days, or with null for both, the trip takes them from its plans (App\Domain\Trips\TripDays).
 * `traveler` counts only when creating: the name of whoever makes the trip, if they are going.
 */
class TripRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'traveler' => ['nullable', 'string', 'max:80'],
            'destination' => ['nullable', 'string', 'max:120'],
            'starts_on' => ['nullable', 'required_with:ends_on', 'date_format:Y-m-d', 'after:1990-01-01', 'before:2100-01-01'],
            'ends_on' => ['nullable', 'required_with:starts_on', 'date_format:Y-m-d', 'after_or_equal:starts_on', 'before:2100-01-01'],
            'show_confirmations' => ['sometimes', 'boolean'],
            'show_prices' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $both = 'Give both days, or neither to take them from the plans.';

        return ['ends_on.after_or_equal' => 'The trip ends before it starts.', 'starts_on.required_with' => $both, 'ends_on.required_with' => $both];
    }
}
