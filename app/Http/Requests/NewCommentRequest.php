<?php

namespace App\Http\Requests;

/** A comment from the browser, which names it so that sending it twice posts it once (docs/OFFLINE.md). */
final class NewCommentRequest extends CommentRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['id' => ['sometimes', 'string', 'ulid', 'lowercase']] + parent::rules();
    }
}
