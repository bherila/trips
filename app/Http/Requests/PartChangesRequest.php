<?php

namespace App\Http\Requests;

use App\Domain\Trips\Parts;
use App\Models\TripPart;
use Illuminate\Support\Arr;

/** Some of a part's details. What is left out stays as it is. */
final class PartChangesRequest extends PartRequest
{
    protected function prepareForValidation(): void
    {
        $part = $this->route('part');
        if ($part instanceof TripPart) {
            $this->mergeIfMissing(Arr::except(Parts::present($part), 'id'));
        }
    }
}
