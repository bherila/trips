<?php

namespace App\Http\Requests;

use Illuminate\Support\Arr;

/** A traveler that an AI app adds. It cannot see who has access, so it can only say that this is the person it acts for. */
final class NewTravelerRequest extends TravelerRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return Arr::except(parent::rules(), 'membership_id') + ['you' => ['sometimes', 'boolean']];
    }
}
