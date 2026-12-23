<?php

namespace App\Domain\Trips;

use App\Models\Plan;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Travelers who arrive on, or leave on, the same flight or train and have no ride at that end.
 * Only when someone else on the trip is not on it too: otherwise nobody is there to collect them.
 */
final readonly class RideGap
{
    /** @param non-empty-list<Lane> $lanes */
    private function __construct(
        public Plan $plan,
        /** @var 'end'|'start' the arrival or the departure */
        public string $edge,
        public array $lanes,
    ) {}

    /**
     * @param  array<string, Lane>  $lanes  every traveler's
     * @return list<self> in order of time
     */
    public static function in(array $lanes): array
    {
        $found = [];
        foreach ($lanes as $lane) {
            foreach ($lane->missingRides() as ['plan' => $plan, 'edge' => $edge]) {
                $riders = $plan->travelers->count();
                if ($riders > 0 && $riders < count($lanes)) {
                    $found[$plan->id.$edge][] = [$plan, $edge, $lane];
                }
            }
        }
        $gaps = array_map(fn (array $same): self => new self($same[0][0], $same[0][1], array_column($same, 2)), array_values($found));
        usort($gaps, fn (self $a, self $b): int => $a->local() <=> $b->local());

        return $gaps;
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

    public function names(): string
    {
        return Arr::join(array_map(fn (Lane $l): string => $l->traveler->name, $this->lanes), ', ', ' and ');
    }
}
