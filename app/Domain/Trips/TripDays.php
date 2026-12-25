<?php

namespace App\Domain\Trips;

use App\Models\Plan;
use App\Models\Trip;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A trip's first and last day: the ones someone set, or else those of its earliest and latest plan.
 * Both are null while a trip has neither. Nothing else reads `starts_on` and `ends_on` as the answer.
 */
final readonly class TripDays
{
    private function __construct(public ?Carbon $first, public ?Carbon $last) {}

    /** Asks the database once, unless the dates are set or the trip was loaded with `withPlanDays`. */
    public static function of(Trip $trip): self
    {
        if ($trip->starts_on !== null) {
            return new self($trip->starts_on, $trip->ends_on);
        }
        $loaded = $trip->getAttributes();
        if (! array_key_exists('plans_min_starts_local', $loaded)) {
            $loaded = Trip::query()->withPlanDays()->findOrFail($trip->id)->getAttributes();
        }

        return self::between([$loaded['plans_min_starts_local'], $loaded['parts_min_starts_on']], [$loaded['plans_max_starts_local'], $loaded['plans_max_ends_local'], $loaded['parts_max_ends_on']]);
    }

    /** @param Collection<int, Plan> $plans all of the trip's plans */
    public static function fromPlans(Trip $trip, Collection $plans): self
    {
        return $trip->starts_on !== null
            ? new self($trip->starts_on, $trip->ends_on)
            : self::between([$plans->min('starts_local'), $trip->parts->min('starts_on')], [$plans->max(fn (Plan $p): Carbon => $p->ends_local ?? $p->starts_local), $trip->parts->max('ends_on')]);
    }

    /**
     * Past only after a day of grace: it may still be the last day where the person is. A trip
     * without days is yet to come.
     */
    public function status(): TripStatus
    {
        return match (true) {
            $this->first === null || $this->first->format('Y-m-d') > now()->format('Y-m-d') => TripStatus::Upcoming,
            $this->last !== null && $this->last->format('Y-m-d') < now()->subDay()->format('Y-m-d') => TripStatus::Past,
            default => TripStatus::InProgress,
        };
    }

    /** For sorting: a trip without days goes after the others. */
    public function order(): string
    {
        return $this->first?->format('Y-m-d') ?? '9999';
    }

    /**
     * @param  array<mixed>  $firsts  days or moments, or null
     * @param  array<mixed>  $lasts
     */
    private static function between(array $firsts, array $lasts): self
    {
        $day = fn (mixed $at): Carbon => Carbon::parse($at)->startOfDay();
        $firsts = array_map($day, array_filter($firsts));

        return $firsts === [] ? new self(null, null) : new self(min($firsts), max([...$firsts, ...array_map($day, array_filter($lasts))]));
    }
}
