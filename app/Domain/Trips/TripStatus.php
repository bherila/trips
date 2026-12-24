<?php

namespace App\Domain\Trips;

/** Where a trip is in time ({@see TripDays::status()}). */
enum TripStatus: string
{
    case InProgress = 'in_progress';
    case Upcoming = 'upcoming';
    case Past = 'past';
}
