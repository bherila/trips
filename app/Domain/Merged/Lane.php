<?php

namespace App\Domain\Merged;

use App\Domain\Plans\PlanKind;
use App\Models\Plan;
use App\Models\Trip;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** One traveler in a merged trip: when they arrive, when they leave, and whether each end has a ride. */
final readonly class Lane
{
    /** Two flights or trains less than this far apart are one journey with a connection. */
    private const CONNECTION_HOURS = 8;

    private function __construct(
        public Trip $trip,
        public ?Plan $arrival,
        public ?Plan $departure,
    ) {}

    /** @param Collection<int, Plan> $plans this trip's own plans, in order */
    public static function of(Trip $trip, Collection $plans): self
    {
        $travel = $plans->filter(fn (Plan $p): bool => $p->kind->isTravel())->sortBy('starts_at')->values()->all();
        if ($travel === []) {
            return new self($trip, null, null);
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

            return new self($trip, $travel[$in], $travel[$out]);
        }

        // One journey only: the way there if it is nearer the start of the trip, else the way home.
        $toStart = abs($trip->starts_on->diffInDays($travel[0]->starts_local));
        $toEnd = abs($trip->ends_on->diffInDays($travel[0]->starts_local));

        return $toStart <= $toEnd ? new self($trip, $travel[$in], null) : new self($trip, null, $travel[0]);
    }

    public function from(): ?Carbon
    {
        return $this->arrival === null ? null : $this->arrival->ends_at ?? $this->arrival->starts_at;
    }

    public function until(): ?Carbon
    {
        return $this->departure?->starts_at;
    }

    /** Whether this traveler is there at a moment, given the local date it falls on. */
    public function isHere(Carbon $at, string $localDate): bool
    {
        return ($this->from() === null || $at >= $this->from())
            && ($this->until() === null || $at < $this->until())
            && $localDate >= $this->trip->starts_on->format('Y-m-d')
            && $localDate <= $this->trip->ends_on->format('Y-m-d');
    }

    /**
     * The ends of the visit with no ride or car near them.
     *
     * @param  Collection<int, Plan>  $all  every plan in the merged trip
     * @return list<array{plan: Plan, edge: 'end'|'start'}>
     */
    public function missingRides(Collection $all): array
    {
        $ground = $all->filter(fn (Plan $p): bool => $p->kind->isGroundTransport()
            && ($p->trip_id === $this->trip->id || $p->travelers->contains('id', $this->trip->id)
                || ($p->merged_trip_id !== null && $p->travelers->isEmpty())));
        $missing = [];

        $from = $this->from();
        if ($this->arrival !== null && $from !== null && ! $this->arrival->ride_not_needed
            && ! $ground->contains(fn (Plan $p): bool => $p->starts_at->between($from->copy()->subHours(2), $from->copy()->addHours(8)))) {
            $missing[] = ['plan' => $this->arrival, 'edge' => 'end'];
        }

        $until = $this->until();
        if ($this->departure !== null && $until !== null && ! $this->departure->ride_not_needed
            && ! $ground->contains(fn (Plan $p): bool => $p->starts_at->between($until->copy()->subHours(12), $until)
                // A rental car still held that day gets its driver to the airport.
                || ($p->kind === PlanKind::Car && $p->starts_at <= $until && $p->ends_at !== null && $p->ends_at >= $until->copy()->subHours(24)))) {
            $missing[] = ['plan' => $this->departure, 'edge' => 'start'];
        }

        return $missing;
    }

    private static function connects(Plan $first, Plan $next): bool
    {
        return ($first->ends_at ?? $first->starts_at)->diffInHours($next->starts_at) < self::CONNECTION_HOURS;
    }
}
