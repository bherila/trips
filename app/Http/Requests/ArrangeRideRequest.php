<?php

namespace App\Http\Requests;

/** `ride_id` and `version` are the ride and the answer the person was looking at, so a newer one is not overwritten. */
final class ArrangeRideRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'string', 'ulid'],
            'edge' => ['required', 'in:start,end'],
            'ride_id' => ['nullable', 'string', 'ulid'],
            // A page from before there were versions sends none.
            'version' => ['nullable', 'string', 'size:32'],
            'choice' => ['required', 'in:driver,transit,rideshare,other,none,open'],
            'driver_id' => ['nullable', 'required_if:choice,driver', 'string', 'ulid'],
            'driver_name' => ['nullable', 'required_if:choice,other', 'string', 'max:80'],
            // With "Public transit: " before it, it fits a plan's provider.
            'route' => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['driver_name.required_if' => 'Say who it is.'];
    }
}
