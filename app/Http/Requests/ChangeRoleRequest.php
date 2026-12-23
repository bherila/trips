<?php

namespace App\Http\Requests;

final class ChangeRoleRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'role' => ['required', 'in:editor,viewer'],
        ];
    }
}
