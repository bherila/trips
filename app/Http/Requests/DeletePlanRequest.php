<?php

namespace App\Http\Requests;

final class DeletePlanRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['version' => ['sometimes', 'string', 'max:64']];
    }
}
