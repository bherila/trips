<?php

namespace App\Http\Requests;

final class OfferRideRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'string', 'ulid'],
            'edge' => ['required', 'in:start,end'],
        ];
    }
}
