<?php

namespace App\Http\Requests;

/** `membership_id` counts only when adding: this traveler is someone who can already open the trip. */
final class TravelerRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'starts_on' => ['nullable', 'date_format:Y-m-d', 'after:1990-01-01', 'before:2100-01-01'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after:1990-01-01', 'before:2100-01-01', 'after_or_equal:starts_on'],
            'membership_id' => ['nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['ends_on.after_or_equal' => 'They leave before they arrive.'];
    }
}
