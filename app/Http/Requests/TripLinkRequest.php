<?php

namespace App\Http\Requests;

final class TripLinkRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'role' => ['required', 'in:editor,viewer'],
            'traveler_id' => ['nullable', 'string', 'ulid'],
            'traveler_name' => ['nullable', 'string', 'max:80'],
        ];
    }
}
