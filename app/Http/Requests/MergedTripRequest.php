<?php

namespace App\Http\Requests;

use App\Models\MergedTrip;

/** `trips` counts only when creating. */
final class MergedTripRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'trips' => ['sometimes', 'array', 'max:'.MergedTrip::MAX_TRIPS],
            'trips.*' => ['string', 'ulid', 'distinct'],
        ];
    }
}
