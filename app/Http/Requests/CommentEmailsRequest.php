<?php

namespace App\Http\Requests;

final class CommentEmailsRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['on' => ['required', 'boolean']];
    }
}
