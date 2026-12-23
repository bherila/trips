<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanPresenter;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * One traveler's days: their own plans, plus shared plans and rides that include them, from the
 * merged trips the viewer is on too.
 *
 * @phpstan-import-type PlanArray from PlanPresenter
 */
final class TripTimeline
{
    /** @return list<array{label: string, plans: list<array{plan: PlanArray, from: string|null}>}> */
    public static function build(User $user, Trip $trip): array
    {
        $viewer = Viewer::of($user, $trip)->mustSee();
        $merged = $trip->mergedTrips()->whereHas('memberships', fn (Builder $m) => $m->where('user_id', $user->id))->with('trips.memberships')->get();
        $mergedIds = $merged->pluck('id');
        $others = $merged->flatMap(fn ($m): Collection => $m->trips->pluck('id'))->unique()->reject(fn (string $id): bool => $id === $trip->id);

        $plans = Plan::query()
            ->where('trip_id', $trip->id)
            ->orWhere(fn (Builder $q) => $q->whereIn('merged_trip_id', $mergedIds)
                ->where(fn (Builder $w) => $w->whereDoesntHave('travelers')->orWhereHas('travelers', fn (Builder $t) => $t->whereKey($trip->id))))
            ->orWhere(fn (Builder $q) => $q->whereIn('trip_id', $others)->where('kind', PlanKind::Ride->value)
                ->whereHas('travelers', fn (Builder $t) => $t->whereKey($trip->id)))
            ->with(['travelers', 'trip.memberships', 'mergedTrip'])
            ->orderBy('starts_at')->orderBy('id')
            ->get();

        $viewers = [$trip->id => $viewer];
        $days = [];
        foreach ($plans as $plan) {
            $subject = $plan->trip ?? $plan->mergedTrip;
            if ($subject === null) {
                continue;
            }
            $viewers[$subject->id] ??= Viewer::of($user, $subject);
            $days[$plan->starts_local->format('D, M j')][] = [
                'plan' => PlanPresenter::present($plan, $viewers[$subject->id]),
                'from' => $plan->trip_id === $trip->id ? null : ($plan->trip !== null ? "From {$plan->trip->traveler}'s trip" : 'Shared plan'),
            ];
        }

        return array_map(fn (string $label, array $list): array => ['label' => $label, 'plans' => $list], array_keys($days), array_values($days));
    }
}
