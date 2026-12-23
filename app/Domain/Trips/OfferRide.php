<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanTimes;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** "I can drive": adds a ride for the driver and passengers that moves with the flight or train it serves. */
final class OfferRide
{
    private const AFTER_ARRIVAL_MINUTES = 25;

    private const BEFORE_DEPARTURE_MINUTES = 165;

    /** @param 'end'|'start' $edge the arrival or the departure of the flight or train */
    public function handle(User $actor, Trip $trip, string $planId, string $edge): Plan
    {
        $driver = Viewer::of($actor, $trip)->mustEdit()->traveler()
            ?? throw ValidationException::withMessages(['plan' => 'Add yourself as a traveler first, then offer the ride.']);

        return DB::transaction(function () use ($actor, $driver, $trip, $planId, $edge): Plan {
            Trip::query()->whereKey($trip->id)->lockForUpdate()->first();
            $lanes = Lane::all($trip, $trip->plans()->with('travelers')->orderBy('starts_at')->orderBy('id')->get());
            $gap = array_find(RideGap::in($lanes), fn (RideGap $g): bool => $g->plan->id === $planId && $g->edge === $edge);
            if ($gap === null) {
                throw ValidationException::withMessages(['plan' => 'Someone has already taken care of that ride.']);
            }
            $travel = $gap->plan;
            if ($travel->travelers->contains('id', $driver->id)) {
                throw ValidationException::withMessages(['plan' => 'You are on it yourself.']);
            }
            if (! $gap->hasTime()) {
                throw ValidationException::withMessages(['plan' => 'Add the '.($gap->arrives() ? 'arrival' : 'departure').' time first.']);
            }

            $moment = $gap->arrives() ? ($travel->ends_at ?? $travel->starts_at) : $travel->starts_at;
            $minutes = $gap->arrives() ? self::AFTER_ARRIVAL_MINUTES : -self::BEFORE_DEPARTURE_MINUTES;
            $place = $gap->place();
            $ride = new Plan([
                'trip_id' => $trip->id,
                'kind' => PlanKind::Ride,
                'title' => mb_substr($driver->name.($gap->arrives() ? ' picks up ' : ' drives ').$gap->names().($gap->arrives() || $place === null ? '' : ' to '.$place), 0, 160),
                'start_has_time' => true,
                'end_has_time' => false,
                'start_zone' => $gap->arrives() ? ($travel->end_zone ?? $travel->start_zone) : $travel->start_zone,
                'start_place' => $gap->arrives() ? $place : null,
                'end_place' => $gap->arrives() ? null : $place,
                'follows_plan_id' => $travel->id,
                'follows_edge' => $edge,
                'follows_minutes' => $minutes,
                'created_by_id' => $actor->id,
            ]);
            PlanTimes::startAt($ride, $moment->copy()->addMinutes($minutes));
            $ride->save();
            $ride->travelers()->sync([$driver->id, ...array_map(fn (Lane $l): string => $l->traveler->id, $gap->lanes)]);

            return $ride->load('travelers');
        });
    }
}
