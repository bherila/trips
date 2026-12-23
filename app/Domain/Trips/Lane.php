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

    /** @param Collection<int, Plan> $plans the plans that include this traveler, in order */
    private function __construct(
        public Traveler $traveler,
        public Carbon $startsOn,
        public Carbon $endsOn,
        private Collection $plans,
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
        $lane = fn (?Plan $arrival, ?Plan $departure): self => new self($traveler, $startsOn, $endsOn, $plans, $arrival, $departure);

        $travel = $plans->filter(fn (Plan $p): bool => $p->kind->isTravel())->sortBy('starts_at')->values()->all();
        if ($travel === []) {
            return $lane(null, null);
        }

        $last = count($travel) - 1;
        $in = 0;
        while ($in < $last && self::connects($travel[$in], $travel[$in + 1])) {
            $in++;
        }
        if ($in < $last) {
            $out = $last;
            while ($out > $in + 1 && self::connects($travel[$out - 1], $travel[$out])) {
                $out--;
            }

            return $lane($travel[$in], $travel[$out]);
        }

        // One journey only: the way there if it is nearer the start of the trip, else the way home.
        $toStart = abs($startsOn->diffInDays($travel[0]->starts_local));
        $toEnd = abs($endsOn->diffInDays($travel[0]->starts_local));

        return $toStart <= $toEnd ? $lane($travel[$in], null) : $lane(null, $travel[0]);
    }

    /** The moment of arrival, or null when only its date is known: midnight is then a placeholder. */
    public function arrivesAt(): ?Carbon
    {
        return match (true) {
            $this->arrival === null => null,
            $this->arrival->ends_at === null => $this->arrival->start_has_time ? $this->arrival->starts_at : null,
            default => $this->arrival->end_has_time ? $this->arrival->ends_at : null,
        };
    }

    public function arrivesOn(): string
    {
        return ($this->arrival->ends_local ?? $this->arrival->starts_local ?? $this->startsOn)->format('Y-m-d');
    }

    /** The moment of departure, or null when only its date is known. */
    public function leavesAt(): ?Carbon
    {
        return $this->departure?->start_has_time ? $this->departure->starts_at : null;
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
     * The ends of the visit with no ride or car near them.
     *
     * @return list<array{plan: Plan, edge: 'end'|'start'}>
     */
    public function missingRides(): array
    {
        $ground = $this->plans->filter(fn (Plan $p): bool => $p->kind->isGroundTransport());
        $missing = [];

        if ($this->arrival !== null && ! $this->arrival->ride_not_needed
            && ! $ground->contains(fn (Plan $p): bool => self::startsNear($p, $this->arrivesAt(), $this->arrivesOn(), 2, 8))) {
            $missing[] = ['plan' => $this->arrival, 'edge' => 'end'];
        }

        if ($this->departure !== null && ! $this->departure->ride_not_needed
            && ! $ground->contains(fn (Plan $p): bool => self::startsNear($p, $this->leavesAt(), $this->leavesOn(), self::BEFORE_DEPARTURE_HOURS, 0)
                || $this->hasCarToLeave($p))) {
            $missing[] = ['plan' => $this->departure, 'edge' => 'start'];
        }

        return $missing;
    }

    /** Hours either side of the moment, or the same day when either time is unknown. */
    private static function startsNear(Plan $ride, ?Carbon $moment, string $date, int $before, int $after): bool
    {
        return $moment !== null && $ride->start_has_time
            ? $ride->starts_at->between($moment->copy()->subHours($before), $moment->copy()->addHours($after))
            : $ride->starts_local->format('Y-m-d') === $date;
    }

    /** A rental car still held when it is time to go gets its driver there. */
    private function hasCarToLeave(Plan $car): bool
    {
        if ($car->kind !== PlanKind::Car || $car->ends_at === null || $car->starts_local->format('Y-m-d') > $this->leavesOn()) {
            return false;
        }
        $leaves = $this->leavesAt();

        return $leaves !== null && $car->end_has_time
            ? $car->ends_at >= $leaves->copy()->subHours(self::BEFORE_DEPARTURE_HOURS)
            : $car->ends_local?->format('Y-m-d') >= $this->leavesOn();
    }

    private static function connects(Plan $first, Plan $next): bool
    {
        return ($first->ends_at ?? $first->starts_at)->diffInHours($next->starts_at) < self::CONNECTION_HOURS;
    }
}
