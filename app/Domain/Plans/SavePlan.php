<?php

namespace App\Domain\Plans;

use App\Domain\Access\Viewer;
use App\Models\MergedTrip;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SavePlan
{
    /** Most plans on one trip or merged trip. */
    public const MAX_PLANS = 300;

    /** @param array<string, mixed> $data validated by App\Http\Requests\PlanRequest */
    public function create(User $actor, Trip|MergedTrip $subject, array $data): Plan
    {
        Viewer::of($actor, $subject)->mustEdit();

        return DB::transaction(function () use ($actor, $subject, $data): Plan {
            $subject->newQuery()->whereKey($subject->id)->lockForUpdate()->first();
            if ($subject->plans()->count() >= self::MAX_PLANS) {
                throw ValidationException::withMessages(['title' => 'This trip has reached its limit of '.self::MAX_PLANS.' plans.']);
            }
            $plan = $subject->plans()->create(self::columns($data) + ['created_by_id' => $actor->id]);
            $this->syncTravelers($plan, $subject, $data);

            return $plan->load('travelers');
        });
    }

    /** @param array<string, mixed> $data the whole plan, validated by App\Http\Requests\PlanRequest */
    public function update(User $actor, Plan $plan, array $data): Plan
    {
        $viewer = Viewer::ofPlan($actor, $plan)->mustEdit();

        return DB::transaction(function () use ($viewer, $plan, $data): Plan {
            $plan = Plan::query()->lockForUpdate()->findOrFail($plan->id);
            $plan->fill(self::columns($data));
            // Moving a ride by hand unties it: its driver chose a time.
            if ($plan->follows_plan_id !== null && $plan->isDirty('starts_at')) {
                $plan->fill(['follows_plan_id' => null, 'follows_edge' => null, 'follows_minutes' => null]);
            }
            $plan->save();
            $this->syncTravelers($plan, $viewer->subject, $data);
            $this->moveFollowers($plan);

            return $plan->load('travelers');
        });
    }

    /**
     * Put the rides that follow this flight or train where they belong. Each knows how far from the
     * arrival or departure it starts, so a time that is cleared and later restored brings it back.
     */
    private function moveFollowers(Plan $plan): void
    {
        foreach (['start' => [$plan->starts_at, $plan->start_has_time], 'end' => [$plan->ends_at, $plan->end_has_time]] as $edge => [$moment, $hasTime]) {
            if ($moment === null || ! $hasTime) {
                continue;
            }
            foreach (Plan::query()->where('follows_plan_id', $plan->id)->where('follows_edge', $edge)->lockForUpdate()->get() as $ride) {
                self::startAt($ride, $moment->copy()->addMinutes($ride->follows_minutes ?? 0));
                $ride->save();
            }
        }
    }

    private static function startAt(Plan $ride, Carbon $start): void
    {
        $length = $ride->ends_at === null ? null : $ride->starts_at->diffInSeconds($ride->ends_at);
        $ride->starts_at = $start;
        $ride->starts_local = Carbon::parse($start->copy()->setTimezone($ride->start_zone)->format('Y-m-d H:i:s'));
        if ($length !== null) {
            $end = $start->copy()->addSeconds((int) $length);
            $ride->ends_at = $end;
            $ride->ends_local = Carbon::parse($end->copy()->setTimezone($ride->end_zone ?? $ride->start_zone)->format('Y-m-d H:i:s'));
        }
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

    /**
     * A ride takes people whose trips share a merged trip with it. A shared plan includes some of
     * its merged trip's travelers, or, with none named, all of them.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncTravelers(Plan $plan, Trip|MergedTrip $subject, array $data): void
    {
        $wanted = array_values(array_unique(array_filter((array) ($data['travelers'] ?? []), is_string(...))));
        if ($subject instanceof Trip && $plan->kind !== PlanKind::Ride) {
            $wanted = [];
        }
        $allowed = $subject instanceof MergedTrip
            ? $subject->trips()->pluck('trips.id')
            : DB::table('merged_trip_trip')
                ->whereIn('merged_trip_id', DB::table('merged_trip_trip')->select('merged_trip_id')->where('trip_id', $subject->id))
                ->where('trip_id', '!=', $subject->id)
                ->pluck('trip_id');
        if (array_diff($wanted, $allowed->all()) !== []) {
            throw ValidationException::withMessages(['travelers' => 'Choose travelers from this merged trip.']);
        }
        $plan->travelers()->sync($wanted);
    }
}
