<?php

namespace App\Domain\Mail;

use App\Domain\Plans\PlanKind;
use Bherila\GenAiLaravel\Schema;

/**
 * How a model reports the bookings in an email: this app's own reader (EmailReader) and a person's
 * own AI app alike. SaveBookings checks what comes back.
 */
final class BookingReport
{
    public const RULES = <<<'TEXT'
        - Report only bookings for a traveler: flights, trains, places to stay, rental cars, rides, and events such as shows and restaurant tables. Leave out advertising, suggestions and offers.
        - Report each flight or train leg separately, in order. Report one entry for a whole hotel stay or car rental.
        - Copy what the email says. Leave a field out when the email does not say it. Never guess a time, a confirmation number or a price.
        - Give dates and times as they appear, in the local time of each place, with that place's IANA time zone, for example America/New_York. If the year is missing, use the one that fits the trip's dates, or the next such date after the email was sent when the trip has none.
        - The trip's travelers are listed by the names the family uses. Report which of them a booking names as passengers or guests, using exactly those names. Leave travelers out when none of them is clearly named.
        - When the email says a booking changed, report only the new details. When it says a booking was cancelled, report it with cancelled set to true.
        TEXT;

    public static function schema(): Schema
    {
        $kinds = array_map(fn (PlanKind $kind): string => $kind->value, array_values(array_filter(PlanKind::cases(), fn (PlanKind $kind): bool => $kind->isBooked())));

        return Schema::object([
            'kind' => Schema::enum($kinds, 'lodging is any place to stay; car is a rental car; ride is a taxi, shuttle or transfer.'),
            'title' => Schema::string('Short name: "United 1234", the hotel\'s name, "Hertz", the show\'s name.'),
            'start_date' => Schema::string('YYYY-MM-DD: departure, check-in, pick-up or start.'),
            'start_time' => Schema::string('HH:MM, 24-hour, local.'),
            'start_zone' => Schema::string('IANA time zone of the start.'),
            'end_date' => Schema::string('YYYY-MM-DD: arrival, check-out, return or end.'),
            'end_time' => Schema::string('HH:MM, 24-hour, local.'),
            'end_zone' => Schema::string('IANA time zone of the end.'),
            'start_place' => Schema::string('For flights the three-letter airport code; for trains the station; otherwise the address or place.'),
            'end_place' => Schema::string('Where it ends, only for flights, trains, rides and cars returned elsewhere.'),
            'provider' => Schema::string('Airline, booking site or company.'),
            'confirmation' => Schema::string('Confirmation or booking number.'),
            'price' => Schema::number('Total paid. When one total covers several entries, give it on the first only.'),
            'currency' => Schema::string('Three-letter currency code of the price.'),
            'notes' => Schema::string('At most two short lines worth having on the day: seat, terminal, gate code, room type.'),
            'travelers' => Schema::arrayOf(Schema::string('One of the trip\'s travelers, as listed.'), 'Who the booking names.'),
            'cancelled' => Schema::boolean('True only when the email says this booking was cancelled.'),
        ], required: ['kind', 'title', 'start_date', 'start_zone']);
    }
}
