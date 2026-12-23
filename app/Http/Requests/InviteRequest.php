<?php

namespace App\Http\Requests;

final class InviteRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:254'],
            'role' => ['required', 'in:editor,viewer'],
            'traveler_id' => ['nullable', 'string', 'ulid'],
            'traveler_name' => ['nullable', 'string', 'max:80'],
        ];
    }
}
