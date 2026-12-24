<?php

namespace App\Http\Requests;

use App\Models\Trip;

/** Some of a trip's details. What is left out stays as it is. */
final class TripChangesRequest extends TripRequest
{
    protected function prepareForValidation(): void
    {
        $trip = $this->route('trip');
        if ($trip instanceof Trip) {
            $this->mergeIfMissing([
                'title' => $trip->title,
                'destination' => $trip->destination,
                'starts_on' => $trip->starts_on?->format('Y-m-d'),
                'ends_on' => $trip->ends_on?->format('Y-m-d'),
            ]);
        }
    }
}
