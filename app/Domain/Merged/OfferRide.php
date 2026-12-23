<?php

namespace App\Domain\Merged;

use App\Domain\Access\Role;
use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanKind;
use App\Models\MergedTrip;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** "I can drive": adds a ride to the driver's own trip that moves with the flight or train it serves. */
final class OfferRide
{
    private const AFTER_ARRIVAL_MINUTES = 25;

    private const BEFORE_DEPARTURE_MINUTES = 165;

    /** @param 'end'|'start' $edge the arrival or the departure of the flight or train */
    public function handle(User $driver, MergedTrip $merged, string $planId, string $edge): Plan
    {
        $viewers = Viewer::ofTripsIn($driver, $merged);

        return DB::transaction(function () use ($driver, $merged, $viewers, $planId, $edge): Plan {
            $merged->newQuery()->whereKey($merged->id)->lockForUpdate()->first();
            $travel = Plan::query()->whereIn('trip_id', array_keys($viewers))->with('trip')->findOrFail($planId);
            $passenger = $travel->trip;
            $mine = $merged->trips->first(fn (Trip $t): bool => $viewers[$t->id]->role === Role::Owner && $t->id !== $travel->trip_id);
            if ($mine === null || $passenger === null) {
                throw ValidationException::withMessages(['plan' => 'Add your own trip here first, then offer the ride.']);
            }

            $plans = Plan::query()->where(fn ($q) => $q->where('merged_trip_id', $merged->id)->orWhereIn('trip_id', array_keys($viewers)))->with('travelers')->get();
            $lane = Lane::of($passenger, $plans->where('trip_id', $passenger->id)->values());
            $open = array_filter($lane->missingRides($plans), fn (array $gap): bool => $gap['plan']->id === $travel->id && $gap['edge'] === $edge);
            if ($open === []) {
                throw ValidationException::withMessages(['plan' => 'Someone has already taken care of that ride.']);
            }

            $arrives = $edge === 'end';
            if (! ($arrives ? $travel->end_has_time : $travel->start_has_time)) {
                throw ValidationException::withMessages(['plan' => 'Add the '.($arrives ? 'arrival' : 'departure').' time first.']);
            }
            $moment = $arrives ? ($travel->ends_at ?? $travel->starts_at) : $travel->starts_at;
            $zone = $arrives ? ($travel->end_zone ?? $travel->start_zone) : $travel->start_zone;
            $minutes = $arrives ? self::AFTER_ARRIVAL_MINUTES : -self::BEFORE_DEPARTURE_MINUTES;
            $start = $moment->copy()->addMinutes($minutes);
            $place = $arrives ? $travel->end_place : $travel->start_place;
            $ride = Plan::query()->create([
                'trip_id' => $mine->id,
                'kind' => PlanKind::Ride,
                'title' => $mine->traveler.($arrives ? ' picks up ' : ' drives ').$passenger->traveler.($arrives || $place === null ? '' : ' to '.$place),
                'starts_at' => $start,
                'starts_local' => Carbon::parse($start->copy()->setTimezone($zone)->format('Y-m-d H:i:s')),
                'start_has_time' => true,
                'end_has_time' => false,
                'start_zone' => $zone,
                'start_place' => $arrives ? $place : null,
                'end_place' => $arrives ? null : $place,
                'follows_plan_id' => $travel->id,
                'follows_edge' => $edge,
                'follows_minutes' => $minutes,
                'created_by_id' => $driver->id,
            ]);
            $ride->travelers()->sync([$passenger->id]);

            return $ride->load('travelers');
        });
    }
}
