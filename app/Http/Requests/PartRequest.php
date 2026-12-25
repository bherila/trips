<?php

namespace App\Http\Requests;

use App\Domain\Trips\Travelers;

/** The whole part. No `travelers` means everyone. */
class PartRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'starts_on' => ['nullable', 'required_with:ends_on', 'date_format:Y-m-d', 'after:1990-01-01', 'before:2100-01-01'],
            'ends_on' => ['nullable', 'required_with:starts_on', 'date_format:Y-m-d', 'after:1990-01-01', 'before:2100-01-01', 'after_or_equal:starts_on'],
            'travelers' => ['sometimes', 'array', 'max:'.Travelers::MAX],
            'travelers.*' => ['string', 'ulid'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'starts_on.required_with' => 'Give the first day too, or neither.',
            'ends_on.required_with' => 'Give the last day too, or neither.',
            'ends_on.after_or_equal' => 'It ends before it starts.',
        ];
    }
}
