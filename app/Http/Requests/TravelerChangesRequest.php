<?php

namespace App\Http\Requests;

use App\Domain\Trips\Travelers;
use App\Models\Traveler;
use Illuminate\Support\Arr;

/** Some of a traveler's details. What is left out stays as it is. */
final class TravelerChangesRequest extends TravelerRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return Arr::except(parent::rules(), 'membership_id');
    }

    protected function prepareForValidation(): void
    {
        $traveler = $this->route('traveler');
        if ($traveler instanceof Traveler) {
            $this->mergeIfMissing(Arr::except(Travelers::present($traveler), 'id'));
        }
    }
}
