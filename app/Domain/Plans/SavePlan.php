<?php

namespace App\Domain\Plans;

use App\Domain\Access\Viewer;
use App\Domain\Trips\OpenItems;
use App\Domain\Trips\RideNews;
use App\Models\Plan;
use App\Models\Traveler;
use App\Models\Trip;
use App\Models\TripPart;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class SavePlan
{
    /** Most plans on one trip. */
    public const MAX_PLANS = 300;

    /**
     * @param  array<string, mixed>  $data  validated by App\Http\Requests\PlanRequest
     * @param  string|null  $id  the new plan's id; a repeat of it returns the plan already there
     */
    public function create(User $actor, Trip $trip, array $data, ?string $id = null): Plan
    {
        $viewer = Viewer::of($actor, $trip)->mustEdit();

        return RideNews::watch($actor, $trip, function () use ($actor, $viewer, $trip, $data, $id): Plan {
            $sent = $id === null ? null : Plan::query()->find($id);
            if ($sent !== null) {
                return $sent->trip_id === $trip->id ? $sent->load('travelers') : throw ValidationException::withMessages(['id' => 'Choose another id for this plan.']);
            }
            if ($trip->plans()->count() >= self::MAX_PLANS) {
                throw ValidationException::withMessages(['title' => 'This trip has reached its limit of '.self::MAX_PLANS.' plans.']);
            }
            $plan = $trip->plans()->make(self::columns($data) + ['renters' => self::renters($trip->id, $data, null), 'part_id' => self::part($trip->id, $data, null), 'created_by_id' => $actor->id]);
            if ($id !== null) {
                $plan->id = $id;
            }
            $plan->save();
            $this->syncTravelers($plan, $data['travelers'] ?? self::usualTravelers($viewer, $plan->kind));
            self::settle($plan, $data);

            return $plan->load('travelers');
        });
    }

    /**
     * @param  array<string, mixed>  $data  the whole plan, validated by App\Http\Requests\PlanRequest
     * @param  string|null  $version  what this person saw when they changed it; null to save whatever it is now
     *
     * @throws PlanChanged when it is no longer that
     */
    public function update(User $actor, Plan $plan, array $data, ?string $version = null): Plan
    {
        Viewer::of($actor, $plan->trip)->mustEdit();

        return RideNews::watch($actor, $plan->trip, function () use ($plan, $data, $version): Plan {
            $plan = self::lockAt($plan, $version);
            $days = self::days($plan);
            $plan->fill(self::columns($data) + ['renters' => self::renters($plan->trip_id, $data, $plan->renters), 'part_id' => self::part($plan->trip_id, $data, $plan->part_id)]);
            // Moving a ride by hand unties it: its driver chose a time.
            if ($plan->follows_plan_id !== null && $plan->isDirty('starts_at')) {
                $plan->fill(['follows_plan_id' => null, 'follows_edge' => null, 'follows_minutes' => null]);
            }
            $plan->save();
            if (isset($data['travelers'])) {
                $this->syncTravelers($plan, $data['travelers']);
            }
            $this->moveFollowers($plan, $days);
            self::settle($plan, $data);

            return $plan->load('travelers');
        });
    }

    /** @throws PlanChanged as for update() */
    public function delete(User $actor, Plan $plan, ?string $version = null): void
    {
        Viewer::of($actor, $plan->trip)->mustEdit();
        RideNews::watch($actor, $plan->trip, fn () => self::lockAt($plan, $version)->delete());
    }

    private static function lockAt(Plan $plan, ?string $version): Plan
    {
        $plan = Plan::query()->with('travelers')->lockForUpdate()->findOrFail($plan->id);

        return $version === null || hash_equals(PlanVersion::of($plan), $version) ? $plan : throw new PlanChanged($plan);
    }

    /**
     * Put the rides that follow this flight or train where they belong. Each knows how far from the
     * arrival or departure it starts, so a time that is cleared and later restored brings it back. While
     * there is no time, a ride moves only when the day does, and then has no time either.
     *
     * @param  array{start: string, end: string}  $were  the days before the change
     */
    private function moveFollowers(Plan $plan, array $were): void
    {
        foreach (['start' => [$plan->starts_at, $plan->start_has_time], 'end' => [$plan->ends_at, $plan->end_has_time]] as $edge => [$moment, $hasTime]) {
            $day = self::days($plan)[$edge];
            $known = $moment !== null && $hasTime;
            if (! $known && $day === $were[$edge]) {
                continue;
            }
            foreach (Plan::query()->where('follows_plan_id', $plan->id)->where('follows_edge', $edge)->lockForUpdate()->get() as $ride) {
                $ride->start_has_time = $known;
                PlanTimes::startAt($ride, $known ? $moment->copy()->addMinutes($ride->follows_minutes ?? 0) : CarbonImmutable::parse($day, $ride->start_zone));
                $ride->save();
            }
        }
    }

    /** @return array{start: string, end: string} the local days on which it starts and ends */
    private static function days(Plan $plan): array
    {
        return ['start' => $plan->starts_local->format('Y-m-d'), 'end' => ($plan->ends_local ?? $plan->starts_local)->format('Y-m-d')];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function columns(array $data): array
    {
        $columns = PlanTimes::columns($data) + ['kind' => PlanKind::from((string) $data['kind']), 'title' => $data['title']];
        foreach (['start_place', 'end_place', 'provider', 'confirmation', 'price_cents', 'currency', 'notes'] as $field) {
            $columns[$field] = $data[$field] ?? null;
        }

        return $columns;
    }

    /** @param array<string, mixed> $data `decides` is what was open until this plan */
    private static function settle(Plan $plan, array $data): void
    {
        if (isset($data['decides'])) {
            OpenItems::settle($plan, (string) $data['decides']);
        }
    }

    /**
     * Who a plan is for when nobody said. PlanDialog.tsx shows the same choice before saving.
     *
     * @return list<string>
     */
    private static function usualTravelers(Viewer $viewer, PlanKind $kind): array
    {
        $me = $viewer->traveler() ?? ($viewer->trip->travelers->count() === 1 ? $viewer->trip->travelers->first() : null);

        return $kind->isPersonal() && $me !== null ? [$me->id] : [];
    }

    /** @param array<mixed> $travelers their ids; none means everyone */
    private function syncTravelers(Plan $plan, array $travelers): void
    {
        $plan->travelers()->sync(self::onTrip($plan->trip_id, 'travelers', $travelers));
    }

    /**
     * Who rents it, which only a car says. Left out, a saved one keeps its own.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $now
     * @return list<string>|null
     */
    private static function renters(string $trip, array $data, ?array $now): ?array
    {
        if ($data['kind'] !== PlanKind::Car->value) {
            return null;
        }

        return isset($data['renters']) ? (self::onTrip($trip, 'renters', $data['renters']) ?: null) : $now;
    }

    /**
     * The part of the trip someone chose for it. Left out, a saved one keeps its own.
     *
     * @param  array<string, mixed>  $data
     */
    private static function part(string $trip, array $data, ?string $now): ?string
    {
        $wanted = array_key_exists('part_id', $data) ? $data['part_id'] : $now;
        if ($wanted !== null && $wanted !== $now && ! TripPart::query()->where('trip_id', $trip)->whereKey($wanted)->exists()) {
            throw ValidationException::withMessages(['part_id' => 'That part is not on this trip. Choose another.']);
        }

        return $wanted;
    }

    /**
     * @param  array<mixed>  $travelers  their ids
     * @return list<string> each once, always in the same order
     */
    private static function onTrip(string $trip, string $field, array $travelers): array
    {
        $wanted = array_values(array_unique(array_filter($travelers, is_string(...))));
        sort($wanted);
        if (Traveler::query()->where('trip_id', $trip)->whereKey($wanted)->count() !== count($wanted)) {
            throw ValidationException::withMessages([$field => 'Choose travelers from this trip.']);
        }

        return $wanted;
    }
}
