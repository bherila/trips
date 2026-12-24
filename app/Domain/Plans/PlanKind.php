<?php

namespace App\Domain\Plans;

enum PlanKind: string
{
    case Flight = 'flight';
    case Train = 'train';
    case Drive = 'drive';
    case Lodging = 'lodging';
    case Car = 'car';
    case Ride = 'ride';
    case Event = 'event';

    public function label(): string
    {
        return match ($this) {
            self::Flight => 'Flight',
            self::Train => 'Train',
            self::Drive => 'Drive',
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

    /**
     * Goes from one place to another with a time at each end. A drive is one: people on the trip in
     * their own car, or in one they rent. It says who is together, but not who is on the trip when, and
     * nobody has to bring them to it.
     */
    public function isJourney(): bool
    {
        return $this->isTravel() || $this === self::Drive;
    }

    /** What an email can confirm. Nobody books their own drive. */
    public function isBooked(): bool
    {
        return $this !== self::Drive;
    }

    /**
     * Whether it is somebody's seat rather than something the group does. Unless told otherwise, a
     * flight, train, drive, car or ride is for whoever adds it; a stay or an event is for everyone.
     */
    public function isPersonal(): bool
    {
        return $this->isTravel() || $this->isGroundTransport();
    }

    /** Gets a traveler to or from the airport or station. */
    public function isGroundTransport(): bool
    {
        return $this === self::Ride || $this === self::Car || $this === self::Drive;
    }
}
