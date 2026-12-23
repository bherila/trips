<?php

namespace App\Http\Requests;

final class AddTripRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'trip_id' => ['required', 'string', 'ulid'],
        ];
    }
}
