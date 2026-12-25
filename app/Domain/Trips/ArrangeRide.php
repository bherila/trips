<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanTimes;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Who gets a traveler from their flight or train, or to it. A new ride is timed from the arrival or
 * departure and follows it (SavePlan) until its driver picks a time. A saved one keeps its time.
 */
final class ArrangeRide
{
    /** Time to get off the plane and collect bags. */
    private const AFTER_ARRIVAL_MINUTES = 25;

    /** Time to drive there and be early. */
    private const BEFORE_DEPARTURE_MINUTES = 165;

    /** @param array<string, mixed> $data validated by App\Http\Requests\ArrangeRideRequest */
    public function handle(User $actor, Trip $trip, array $data): void
    {
        Viewer::of($actor, $trip)->mustEdit();

        RideNews::watch($actor, $trip, function () use ($actor, $trip, $data): void {
            $transfer = array_find(Transfer::all(self::lanes($trip)), fn (Transfer $t): bool => $t->plan->id === $data['plan_id'] && $t->edge === $data['edge'] && $t->by?->id === ($data['ride_id'] ?? null))
                ?? throw self::changed();
            if (isset($data['version']) && ! hash_equals($transfer->version(), $data['version'])) {
                throw self::changed();
            }
            if (! $transfer->isSimple()) {
                throw ValidationException::withMessages(['plan' => 'That ride was changed by hand. Edit it on the itinerary.']);
            }

            if ($data['choice'] === 'none' || $data['choice'] === 'open') {
                $transfer->by?->delete();
            } elseif ($data['choice'] === 'driver') {
                $driver = $trip->travelers()->whereKey((string) $data['driver_id'])->first()
                    ?? throw ValidationException::withMessages(['driver_id' => 'Choose someone on this trip.']);
                self::save($actor, $transfer, $driver->name, $driver);
            } else {
                $route = trim((string) ($data['route'] ?? ''));
                self::save($actor, $transfer, match ($data['choice']) {
                    'rideshare' => Transfer::RIDESHARE,
                    'transit' => Transfer::TRANSIT,
                    default => (string) $data['driver_name'],
                }, null, $data['choice'] === 'transit' ? $route : '');
            }
            $transfer->plan->update([$transfer->arrives() ? 'no_ride_after' : 'no_ride_before' => $data['choice'] === 'none']);
        });
    }

    private static function changed(): ValidationException
    {
        return ValidationException::withMessages(['plan' => 'That ride has changed since you opened this. Close it and look again.']);
    }

    /** @return array<string, Lane> as they are now: RideNews has locked the trip */
    private static function lanes(Trip $trip): array
    {
        return Lane::all($trip->loadMissing('parts.travelers'), $trip->plans()->with('travelers')->orderBy('starts_at')->orderBy('id')->get());
    }

    /**
     * @param  Traveler|null  $driver  null when it is nobody on the trip
     * @param  string  $route  for public transit
     */
    private static function save(User $actor, Transfer $transfer, string $name, ?Traveler $driver, string $route = ''): Plan
    {
        if ($driver !== null && ($transfer->plan->travelers->isEmpty() || $transfer->plan->travelers->contains('id', $driver->id))) {
            throw ValidationException::withMessages(['plan' => $driver->name.' is on it too.']);
        }
        $ride = $transfer->by ?? self::timed($actor, $transfer);
        $ride->fill(['title' => $transfer->title($name), 'provider' => $driver === null ? $name.($route === '' ? '' : ': '.$route) : null])->save();
        $ride->travelers()->sync([...($driver === null ? [] : [$driver->id]), ...$transfer->riders()]);

        return $ride->load('travelers');
    }

    private static function timed(User $actor, Transfer $transfer): Plan
    {
        $travel = $transfer->plan;
        $arrives = $transfer->arrives();
        $minutes = $arrives ? self::AFTER_ARRIVAL_MINUTES : -self::BEFORE_DEPARTURE_MINUTES;
        $ride = new Plan([
            'trip_id' => $travel->trip_id,
            'kind' => PlanKind::Ride,
            // With no time yet it is only on the day. It gets one when the flight does.
            'start_has_time' => $transfer->hasTime(),
            'end_has_time' => false,
            'start_zone' => $arrives ? ($travel->end_zone ?? $travel->start_zone) : $travel->start_zone,
            'start_place' => $arrives ? $transfer->place() : null,
            'end_place' => $arrives ? null : $transfer->place(),
            'follows_plan_id' => $travel->id,
            'follows_edge' => $transfer->edge,
            'follows_minutes' => $minutes,
            'created_by_id' => $actor->id,
        ]);
        PlanTimes::startAt($ride, ($arrives ? ($travel->ends_at ?? $travel->starts_at) : $travel->starts_at)->copy()->addMinutes($transfer->hasTime() ? $minutes : 0));

        return $ride;
    }
}
