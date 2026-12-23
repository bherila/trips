<?php

namespace App\Http\Requests;

use App\Domain\Mail\BookingReport;
use App\Domain\Mail\SaveBookings;
use App\Domain\Trips\Travelers;

/**
 * The bookings someone's own AI app read in an email. What a booking cannot do without is checked
 * here, so the app is told; SaveBookings leaves out any other detail that is wrong.
 */
final class BookingsRequest extends SubjectRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $plan = (new PlanRequest)->rules();

        return [
            'bookings' => ['required', 'array', 'max:'.SaveBookings::MAX_BOOKINGS],
            'bookings.*' => ['required', 'array:'.implode(',', array_keys(BookingReport::schema()->toArray()['properties']))],
            'bookings.*.kind' => $plan['kind'],
            'bookings.*.title' => $plan['title'],
            'bookings.*.start_date' => $plan['start_date'],
            'bookings.*.start_zone' => $plan['start_zone'],
            'bookings.*.travelers' => ['sometimes', 'array', 'max:'.Travelers::MAX],
        ];
    }
}
