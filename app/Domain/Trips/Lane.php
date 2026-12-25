<?php

namespace App\Domain\Trips;

use App\Domain\Plans\PlanKind;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\TripPart;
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
        public ?Carbon $startsOn,
        public ?Carbon $endsOn,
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
    public static function all(Trip $trip, Collection $plans, ?TripDays $days = null): array
    {
        $days ??= TripDays::fromPlans($trip, $plans);
        $lanes = [];
        foreach ($trip->travelers as $traveler) {
            $lanes[$traveler->id] = self::of($trip, $days, $traveler, $plans, $plans->filter(fn (Plan $p): bool => $p->travelers->isEmpty() || $p->travelers->contains('id', $traveler->id))->values());
        }

        return $lanes;
    }

    /**
     * @param  Collection<int, Plan>  $all  the trip's plans
     * @param  Collection<int, Plan>  $plans  this traveler's
     */
    private static function of(Trip $trip, TripDays $days, Traveler $traveler, Collection $all, Collection $plans): self
    {
        $parts = self::partDays($trip, $traveler);
        [$first, $last] = $parts === null ? [$days->first, $days->last] : self::withOwn($parts, $plans);
        $startsOn = $traveler->starts_on ?? $first;
        $endsOn = $traveler->ends_on ?? $last;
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

        // One journey only. Dates that come from the flights themselves cannot say which way it goes.
        $home = $trip->starts_on === null && $traveler->starts_on === null && $traveler->ends_on === null && $parts === null
            ? self::looksLikeWayHome($first, $all, $plans)
            : self::isNearerEnd($first[0]->starts_local, $traveler->starts_on ?? $parts[0] ?? $startsOn, $traveler->ends_on ?? $parts[1] ?? $endsOn);

        return $home ? $lane(null, $first[0]) : $lane($first[1], null);
    }

    /**
     * The first and last day of the parts they are on. Null when those cannot say: they are on none, one
     * of theirs has no dates yet, or every part is for everyone.
     *
     * @return array{Carbon, Carbon}|null
     */
    private static function partDays(Trip $trip, Traveler $traveler): ?array
    {
        $theirs = $trip->parts->filter(fn (TripPart $part): bool => $part->isFor($traveler));
        [$first, $last] = [$theirs->min('starts_on'), $theirs->max('ends_on')];

        return $first === null || $last === null || $theirs->contains('starts_on', null) || $trip->parts->every(fn (TripPart $part): bool => $part->travelers->isEmpty())
            ? null
            : [$first, $last];
    }

    /**
     * What someone has for themselves outside their parts counts too, such as a flight the day before.
     *
     * @param  array{Carbon, Carbon}  $days
     * @param  Collection<int, Plan>  $plans  theirs
     * @return array{Carbon, Carbon}
     */
    private static function withOwn(array $days, Collection $plans): array
    {
        [$first, $last] = $days;
        foreach ($plans as $plan) {
            if ($plan->travelers->isNotEmpty()) {
                $first = min($first, $plan->starts_local->copy()->startOfDay());
                $last = max($last, ($plan->ends_local ?? $plan->starts_local)->copy()->startOfDay());
            }
        }

        return [$first, $last];
    }

    private static function isNearerEnd(Carbon $leaves, ?Carbon $start, ?Carbon $end): bool
    {
        return $start !== null && $end !== null && abs($start->diffInDays($leaves)) > abs($end->diffInDays($leaves));
    }

    /**
     * It leaves from where someone landed before, or else comes after what they do on the trip. With
     * nothing to go by it is the way there, which people add first.
     *
     * @param  array{Plan, Plan}  $journey
     * @param  Collection<int, Plan>  $all
     * @param  Collection<int, Plan>  $plans
     */
    private static function looksLikeWayHome(array $journey, Collection $all, Collection $plans): bool
    {
        [$first, $last] = $journey;
        $place = fn (?string $name): string => mb_strtolower(trim($name ?? ''));
        $others = $all->filter(fn (Plan $p): bool => $p->kind->isTravel() && ! $p->is($first) && ! $p->is($last));
        $landed = fn (string $where, Collection $flights): bool => $where !== '' && $flights->contains(fn (Plan $p): bool => $place($p->end_place) === $where);
        $fromThere = $landed($place($first->start_place), $others->filter(fn (Plan $p): bool => $p->starts_at < $first->starts_at));
        $toThere = $landed($place($last->end_place), $others);
        if ($fromThere !== $toThere) {
            return $fromThere;
        }

        // A drive may be on the way to the flight.
        $there = $plans->reject(fn (Plan $p): bool => $p->kind->isJourney() || $p->kind === PlanKind::Ride);
        if ($there->isEmpty()) {
            return false;
        }
        $leaves = $first->starts_local->copy()->startOfDay();
        $from = $there->min('starts_local')->copy()->startOfDay();
        $until = $there->max(fn (Plan $p): Carbon => $p->ends_local ?? $p->starts_local)->copy()->startOfDay();

        return self::isNearerEnd($leaves, $from, $until) || ($from->equalTo($until) && $leaves > $until);
    }

    /** Whether the only journey they have is the way home. */
    public function isHomeward(): bool
    {
        return $this->arrival === null && $this->departure !== null;
    }

    /** The moment of arrival, or null when only its date is known. */
    public function arrivesAt(): ?Carbon
    {
        return $this->arrival === null ? null : self::landsAt($this->arrival);
    }

    public function arrivesOn(): ?string
    {
        return $this->arrival === null ? $this->startsOn?->format('Y-m-d') : self::landsOn($this->arrival);
    }

    /** The moment of departure, or null when only its date is known. */
    public function leavesAt(): ?Carbon
    {
        return $this->departure === null ? null : self::takesOffAt($this->departure);
    }

    public function leavesOn(): ?string
    {
        return ($this->departure->starts_local ?? $this->endsOn)?->format('Y-m-d');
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
