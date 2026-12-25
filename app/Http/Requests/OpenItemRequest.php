<?php

namespace App\Http\Requests;

use App\Domain\Plans\PlanKind;
use App\Domain\Trips\Travelers;
use Illuminate\Validation\Rule;

/** The whole item. No `travelers` means everyone, or everyone on its part. */
class OpenItemRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:160'],
            'kind' => ['nullable', Rule::enum(PlanKind::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'part_id' => ['nullable', 'string', 'ulid'],
            'travelers' => ['sometimes', 'array', 'max:'.Travelers::MAX],
            'travelers.*' => ['string', 'ulid'],
        ];
    }
}
