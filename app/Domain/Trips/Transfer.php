<?php

namespace App\Domain\Trips;

use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanVersion;
use App\Models\Plan;
use App\Models\Traveler;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/** Getting travelers from the flight or train they arrive on, or to the one they leave on. */
final readonly class Transfer
{
    /** The company on a ride nobody in particular drives. */
    public const RIDESHARE = 'Rideshare';

    /** The same for public transit, with ": " and the line or route after it when someone says which. */
    public const TRANSIT = 'Public transit';

    /** @param non-empty-list<Lane> $lanes */
    private function __construct(
        public Plan $plan,
        /** @var 'end'|'start' the arrival or the departure */
        public string $edge,
        /** Whether this is where the trip is, not at home. */
        public bool $there,
        /** The ride or car that covers it. */
        public ?Plan $by,
        public array $lanes,
    ) {}

    /**
     * People on the same flight with the same ride share one.
     *
     * @param  array<string, Lane>  $lanes  every traveler's
     * @return list<self> in order of time
     */
    public static function all(array $lanes): array
    {
        $found = [];
        foreach ($lanes as $lane) {
            foreach ($lane->ends() as ['plan' => $plan, 'edge' => $edge, 'there' => $there, 'by' => $by]) {
                $found[$plan->id.$edge.$by?->id][] = [$plan, $edge, $there, $by, $lane];
            }
        }
        $all = array_map(fn (array $same): self => new self($same[0][0], $same[0][1], in_array(true, array_column($same, 2), true), $same[0][3], array_column($same, 4)), array_values($found));
        usort($all, fn (self $a, self $b): int => $a->local() <=> $b->local());

        return $all;
    }

    /**
     * Whether to ask who will help. Only where the trip is, and only when someone else on it is not
     * on that flight too: otherwise nobody is there to collect them.
     *
     * @param  int  $travelers  how many are on the trip
     */
    public function isMissing(int $travelers): bool
    {
        $riders = $this->plan->travelers->count();

        return $this->there && $this->by === null && ! $this->notNeeded() && $riders > 0 && $riders < $travelers;
    }

    public function notNeeded(): bool
    {
        return $this->arrives() ? $this->plan->no_ride_after : $this->plan->no_ride_before;
    }

    public function arrives(): bool
    {
        return $this->edge === 'end';
    }

    public function local(): Carbon
    {
        return $this->arrives() ? ($this->plan->ends_local ?? $this->plan->starts_local) : $this->plan->starts_local;
    }

    public function hasTime(): bool
    {
        return $this->arrives() ? $this->plan->end_has_time : $this->plan->start_has_time;
    }

    public function place(): ?string
    {
        return $this->arrives() ? $this->plan->end_place : $this->plan->start_place;
    }

    /** The place, or what to call it when the plan does not say. */
    public function where(): string
    {
        return $this->place() ?? ($this->plan->kind === PlanKind::Train ? 'the station' : 'the airport');
    }

    public function names(): string
    {
        return Arr::join(array_map(fn (Lane $l): string => $l->traveler->name, $this->lanes), ', ', ' and ');
    }

    /** @return list<string> the ids of the travelers who need it */
    public function riders(): array
    {
        return array_map(fn (Lane $l): string => $l->traveler->id, $this->lanes);
    }

    /**
     * Travelers on the ride who are not on the flight: whoever drives.
     *
     * @return Collection<int, Traveler>
     */
    public function drivers(): Collection
    {
        return $this->by === null ? new Collection : $this->by->travelers->whereNotIn('id', $this->riders())->values();
    }

    /**
     * Whether changing who drives may rewrite or delete the ride: it was made for this flight, still
     * follows it, and has at most one driver. Any other ride or car is changed as a plan.
     */
    public function isSimple(): bool
    {
        return $this->by === null || ($this->by->kind === PlanKind::Ride && $this->by->follows_plan_id === $this->plan->id && $this->by->follows_edge === $this->edge
            && $this->by->travelers->isNotEmpty() && $this->drivers()->count() <= 1);
    }

    /** The line or route of a ride by public transit, empty when it does not say. Null for any other ride. */
    public static function route(?string $provider): ?string
    {
        return match (true) {
            $provider === self::TRANSIT => '',
            $provider !== null && str_starts_with($provider, self::TRANSIT.': ') => mb_substr($provider, mb_strlen(self::TRANSIT) + 2),
            default => null,
        };
    }

    /** @return 'driver'|'none'|'open'|'other'|'rideshare'|'transit' */
    public function choice(): string
    {
        return match (true) {
            $this->by === null => $this->notNeeded() ? 'none' : 'open',
            $this->drivers()->isNotEmpty() => 'driver',
            $this->by->provider === self::RIDESHARE => 'rideshare',
            self::route($this->by->provider) !== null => 'transit',
            default => 'other',
        };
    }

    /** Changes with the answer and with the ride, so a newer one is never overwritten unseen. For whoever may change it. */
    public function version(): string
    {
        return substr(hash('sha256', json_encode([$this->by?->id, $this->by === null ? null : PlanVersion::of($this->by), $this->notNeeded()], JSON_THROW_ON_ERROR)), 0, 32);
    }

    /** What to call the ride when this person or service provides it. */
    public function title(string $by): string
    {
        $place = $this->place();

        return mb_substr(match (true) {
            $by === self::RIDESHARE || $by === self::TRANSIT => $by.' for '.$this->names().($place === null ? '' : ($this->arrives() ? ' from ' : ' to ').$place),
            $this->arrives() => $by.' picks up '.$this->names(),
            default => $by.' drives '.$this->names().($place === null ? '' : ' to '.$place),
        }, 0, 160);
    }
}
