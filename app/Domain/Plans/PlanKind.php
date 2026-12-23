<?php

namespace App\Domain\Plans;

enum PlanKind: string
{
    case Flight = 'flight';
    case Train = 'train';
    case Lodging = 'lodging';
    case Car = 'car';
    case Ride = 'ride';
    case Event = 'event';

    public function label(): string
    {
        return match ($this) {
            self::Flight => 'Flight',
            self::Train => 'Train',
            self::Lodging => 'Place to stay',
            self::Car => 'Rental car',
            self::Ride => 'Ride',
            self::Event => 'Event',
        };
    }

    /** Brings a traveler to the place, or takes them home. */
    public function isTravel(): bool
    {
        return $this === self::Flight || $this === self::Train;
    }

    /** Gets a traveler to or from the airport or station. */
    public function isGroundTransport(): bool
    {
        return $this === self::Ride || $this === self::Car;
    }
}
