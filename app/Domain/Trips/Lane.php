<?php

namespace App\Domain\Trips;

use App\Domain\Plans\PlanKind;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** One traveler on a trip: when they arrive, when they leave, and whether each end has a ride. */
final readonly class Lane
{
    /** Two flights or trains less than this far apart are one journey with a connection. */
    private const CONNECTION_HOURS = 8;

    /** A ride, or the return of a rental car, this long before leaving is for the way there. */
    private const BEFORE_DEPARTURE_HOURS = 12;

    /**
     * @param  Collection<int, Plan>  $plans  the plans that include this traveler, in order
     * @param  list<array{Plan, Plan}>  $journeys  the first and last flight or train of each
     */
    private function __construct(
        public Traveler $traveler,
        public Carbon $startsOn,
        public Carbon $endsOn,
        private Collection $plans,
        private array $journeys,
        public ?Plan $arrival,
        public ?Plan $departure,
    ) {}

    /**
     * Every traveler's lane, in the order they were added.
     *
     * @param  Collection<int, Plan>  $plans  all of the trip's plans in order, with travelers loaded
     * @return array<string, self> keyed by traveler id
     */
    public static function all(Trip $trip, Collection $plans): array
    {
        $lanes = [];
        foreach ($trip->travelers as $traveler) {
            $lanes[$traveler->id] = self::of($trip, $traveler, $plans->filter(fn (Plan $p): bool => $p->travelers->isEmpty() || $p->travelers->contains('id', $traveler->id))->values());
        }

        return $lanes;
    }

    /** @param Collection<int, Plan> $plans */
    private static function of(Trip $trip, Traveler $traveler, Collection $plans): self
    {
        $startsOn = $traveler->starts_on ?? $trip->starts_on;
        $endsOn = $traveler->ends_on ?? $trip->ends_on;
        $journeys = [];
        foreach ($plans->filter(fn (Plan $p): bool => $p->kind->isTravel())->sortBy('starts_at') as $plan) {
            $last = array_key_last($journeys);
            if ($last !== null && self::connects($journeys[$last][1], $plan)) {
                $journeys[$last][1] = $plan;
            } else {
                $journeys[] = [$plan, $plan];
            }
        }
        $lane = fn (?Plan $arrival, ?Plan $departure): self => new self($traveler, $startsOn, $endsOn, $plans, $journeys, $arrival, $departure);
        if ($journeys === []) {
            return $lane(null, null);
        }

        $first = $journeys[0];
        $last = $journeys[count($journeys) - 1];
        if (count($journeys) > 1) {
            return $lane($first[1], $last[0]);
        }

        // One journey only: the way there if it is nearer the start of the trip, else the way home.
        $toStart = abs($startsOn->diffInDays($first[0]->starts_local));
        $toEnd = abs($endsOn->diffInDays($first[0]->starts_local));

        return $toStart <= $toEnd ? $lane($first[1], null) : $lane(null, $first[0]);
    }

    /** The moment of arrival, or null when only its date is known. */
    public function arrivesAt(): ?Carbon
    {
        return $this->arrival === null ? null : self::landsAt($this->arrival);
    }

    public function arrivesOn(): string
    {
        return $this->arrival === null ? $this->startsOn->format('Y-m-d') : self::landsOn($this->arrival);
    }

    /** The moment of departure, or null when only its date is known. */
    public function leavesAt(): ?Carbon
    {
        return $this->departure === null ? null : self::takesOffAt($this->departure);
    }

    public function leavesOn(): string
    {
        return ($this->departure->starts_local ?? $this->endsOn)->format('Y-m-d');
    }

    /** Whether this traveler is there at a moment, given the local date it falls on. */
    public function isHere(Carbon $at, string $localDate): bool
    {
        return ($this->arrivesAt() !== null ? $at >= $this->arrivesAt() : $localDate >= $this->arrivesOn())
            && ($this->leavesAt() !== null ? $at < $this->leavesAt() : $localDate <= $this->leavesOn())
            && $localDate >= $this->startsOn->format('Y-m-d')
            && $localDate <= $this->endsOn->format('Y-m-d');
    }

    /**
     * Both ends of every journey, each with the ride or car that covers it, if any. `there` marks the
     * arrival and the departure: the ends where someone on the trip may have to help.
     *
     * @return list<array{plan: Plan, edge: 'end'|'start', there: bool, by: Plan|null}>
     */
    public function ends(): array
    {
        $ends = [];
        foreach ($this->journeys as [$first, $last]) {
            $ends[] = ['plan' => $first, 'edge' => 'start', 'there' => $first->is($this->departure), 'by' => $this->rideFor($first, 'start')];
            $ends[] = ['plan' => $last, 'edge' => 'end', 'there' => $last->is($this->arrival), 'by' => $this->rideFor($last, 'end')];
        }

        return $ends;
    }

    /** The ride made for this end, or else the first one near it that is not for another of their flights. */
    private function rideFor(Plan $travel, string $edge): ?Plan
    {
        $ground = $this->plans->filter(fn (Plan $p): bool => $p->kind->isGroundTransport());
        $tied = $ground->first(fn (Plan $p): bool => $p->follows_plan_id === $travel->id && $p->follows_edge === $edge);
        $free = $ground->reject(fn (Plan $p): bool => $p->follows_plan_id !== null && $this->plans->contains('id', $p->follows_plan_id));

        return $tied ?? ($edge === 'end'
            ? $free->first(fn (Plan $p): bool => self::startsNear($p, self::landsAt($travel), self::landsOn($travel), 2, 8))
            : $free->first(fn (Plan $p): bool => self::startsNear($p, self::takesOffAt($travel), $travel->starts_local->format('Y-m-d'), self::BEFORE_DEPARTURE_HOURS, 0) || self::hasCarUntil($p, $travel)));
    }

    /** Hours either side of the moment, or the same day when either time is unknown. */
    private static function startsNear(Plan $ride, ?Carbon $moment, string $date, int $before, int $after): bool
    {
        return $moment !== null && $ride->start_has_time
            ? $ride->starts_at->between($moment->copy()->subHours($before), $moment->copy()->addHours($after))
            : $ride->starts_local->format('Y-m-d') === $date;
    }

    /** A rental car still held when it is time to go gets its driver there. */
    private static function hasCarUntil(Plan $car, Plan $travel): bool
    {
        $leavesOn = $travel->starts_local->format('Y-m-d');
        if ($car->kind !== PlanKind::Car || $car->ends_at === null || $car->starts_local->format('Y-m-d') > $leavesOn) {
            return false;
        }
        $leaves = self::takesOffAt($travel);

        return $leaves !== null && $car->end_has_time
            ? $car->ends_at >= $leaves->copy()->subHours(self::BEFORE_DEPARTURE_HOURS)
            : $car->ends_local?->format('Y-m-d') >= $leavesOn;
    }

    /** The moment a flight lands, or null when only its date is known: midnight is then a placeholder. */
    private static function landsAt(Plan $travel): ?Carbon
    {
        return $travel->ends_at === null
            ? ($travel->start_has_time ? $travel->starts_at : null)
            : ($travel->end_has_time ? $travel->ends_at : null);
    }

    private static function landsOn(Plan $travel): string
    {
        return ($travel->ends_local ?? $travel->starts_local)->format('Y-m-d');
    }

    private static function takesOffAt(Plan $travel): ?Carbon
    {
        return $travel->start_has_time ? $travel->starts_at : null;
    }

    private static function connects(Plan $first, Plan $next): bool
    {
        return ($first->ends_at ?? $first->starts_at)->diffInHours($next->starts_at) < self::CONNECTION_HOURS;
    }
}
