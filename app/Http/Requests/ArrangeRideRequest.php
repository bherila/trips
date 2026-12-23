<?php

namespace App\Http\Requests;

/** `ride_id` is the ride the person was looking at, if there was one, so a newer choice is not overwritten. */
final class ArrangeRideRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'string', 'ulid'],
            'edge' => ['required', 'in:start,end'],
            'ride_id' => ['nullable', 'string', 'ulid'],
            'choice' => ['required', 'in:driver,rideshare,other,none,open'],
            'driver_id' => ['nullable', 'required_if:choice,driver', 'string', 'ulid'],
            'driver_name' => ['nullable', 'required_if:choice,other', 'string', 'max:80'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['driver_name.required_if' => 'Say who it is.'];
    }
}
