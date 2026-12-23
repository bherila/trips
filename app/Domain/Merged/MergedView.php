<?php

namespace App\Domain\Merged;

use App\Domain\Access\Role;
use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanPresenter;
use App\Models\MergedTrip;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Lines up the trips in a merged trip: a column for each traveler, a block for each day, each plan
 * across the people it is for, who is there when, and who has no ride yet. The number of queries
 * does not grow with travelers or plans. Everything it returns has been through PlanPresenter.
 *
 * @phpstan-import-type PlanArray from PlanPresenter
 *
 * @phpstan-type Row array{plan: PlanArray, column: int, span: int, everyone: bool, with: list<string>, here: list<bool>, lanes: list<string>}
 * @phpstan-type Block array{label: string, detail: string|null, rows: list<Row>, here: list<bool>}
 * @phpstan-type Gap array{plan_id: string, edge: 'end'|'start', name: string, message: string, detail: string, can_drive: bool, can_dismiss: bool}
 * @phpstan-type View array{lanes: list<array{id: string, name: string, detail: string, tone: int, mine: bool, can_remove: bool}>, blocks: list<Block>, gaps: list<Gap>, dates: string|null, together: string|null}
 */
final class MergedView
{
    /** @return View */
    public static function build(User $user, MergedTrip $merged): array
    {
        $viewer = Viewer::of($user, $merged)->mustSee();
        $merged->loadMissing('trips.memberships');
        $viewers = Viewer::ofTripsIn($user, $merged);
        $joined = array_keys($viewers);
        $plans = Plan::query()
            ->where(fn ($q) => $q->where('merged_trip_id', $merged->id)->orWhereIn('trip_id', $joined))
            ->with('travelers')
            ->orderBy('starts_at')->orderBy('id')
            ->get();

        // Someone may ride along who has since left this merged trip; only its own lanes count.
        $covers = [];
        foreach ($plans as $plan) {
            $covers[$plan->id] = self::covers($plan, $joined);
        }
        $order = LaneOrder::best($joined, array_values($covers));
        $lanes = [];
        foreach ($order as $id) {
            $trip = $merged->trips->firstWhere('id', $id);
            if ($trip instanceof Trip) {
                $lanes[$id] = Lane::of($trip, $plans->where('trip_id', $id)->values());
            }
        }

        $rowsByDay = [];
        foreach ($plans as $plan) {
            $planViewer = $plan->trip_id === null ? $viewer : $viewers[$plan->trip_id];
            $rowsByDay[$plan->starts_local->format('Y-m-d')][] = self::row($plan, $planViewer, $covers[$plan->id], $order, $lanes);
        }

        return [
            'lanes' => array_values(array_map(fn (Lane $lane): array => [
                'id' => $lane->trip->id,
                'name' => $lane->trip->traveler,
                'detail' => self::laneDetail($lane),
                // The colour follows the order people joined, so it stays put when columns move.
                'tone' => (int) array_search($lane->trip->id, $joined, true) % 4 + 1,
                'mine' => $viewers[$lane->trip->id]->isOwner(),
                'can_remove' => $viewer->isOwner() || $viewers[$lane->trip->id]->isOwner(),
            ], $lanes)),
            'blocks' => self::blocks($rowsByDay, array_values($lanes)),
            'gaps' => self::gaps($lanes, $plans, $viewers),
            'dates' => self::dates($merged->trips),
            'together' => self::together(array_values($lanes)),
        ];
    }

    /**
     * @param  list<string>  $joined
     * @return list<string>
     */
    private static function covers(Plan $plan, array $joined): array
    {
        $named = array_values(array_intersect($joined, $plan->travelers->pluck('id')->all()));
        if ($plan->trip_id !== null) {
            return array_values(array_unique([$plan->trip_id, ...$named]));
        }

        return $named === [] ? $joined : $named;
    }

    /**
     * @param  list<string>  $covers
     * @param  list<string>  $order
     * @param  array<string, Lane>  $lanes
     * @return Row
     */
    private static function row(Plan $plan, Viewer $viewer, array $covers, array $order, array $lanes): array
    {
        $columns = array_map(fn (string $id): int => (int) array_search($id, $order, true) + 1, $covers);
        $adjacent = $columns !== [] && max($columns) - min($columns) + 1 === count($columns);
        $column = $columns === [] ? 1 : ($adjacent ? min($columns) : $columns[0]);
        $day = $plan->starts_local->format('Y-m-d');
        // A plan with no time counts as the middle of its day, so arrival morning is not "here".
        $at = $plan->start_has_time ? $plan->starts_at : $plan->starts_at->copy()->addHours(12);

        return [
            'plan' => PlanPresenter::present($plan, $viewer),
            'column' => $column,
            'span' => $adjacent ? count($columns) : 1,
            'everyone' => count($covers) === count($order) && count($order) > 1,
            'with' => $adjacent ? [] : array_map(fn (string $id): string => $lanes[$id]->trip->traveler, array_slice($covers, 1)),
            'here' => array_values(array_map(fn (Lane $lane): bool => $lane->isHere($at, $day), $lanes)),
            'lanes' => $covers,
        ];
    }

    /**
     * Days with plans, and each stretch of days between them with none.
     *
     * @param  array<string, list<Row>>  $rowsByDay
     * @param  list<Lane>  $lanes
     * @return list<Block>
     */
    private static function blocks(array $rowsByDay, array $lanes): array
    {
        ksort($rowsByDay);
        $blocks = [];
        $previous = null;
        foreach ($rowsByDay as $day => $rows) {
            $date = CarbonImmutable::parse($day);
            if ($previous !== null && $previous->addDay() < $date) {
                $blocks[] = self::quiet($previous->addDay(), $date->subDay(), $lanes);
            }
            $blocks[] = ['label' => $date->format('D, M j'), 'detail' => null, 'rows' => $rows, 'here' => []];
            $previous = $date;
        }

        return $blocks;
    }

    /**
     * @param  list<Lane>  $lanes
     * @return Block
     */
    private static function quiet(CarbonImmutable $first, CarbonImmutable $last, array $lanes): array
    {
        $noon = Carbon::parse($first->format('Y-m-d').' 12:00');

        return [
            'label' => $first->equalTo($last) ? $first->format('D, M j') : $first->format('D').' to '.$last->format('D'),
            'detail' => $first->equalTo($last) ? null : $first->format('M j').' to '.$last->format($first->isSameMonth($last) ? 'j' : 'M j'),
            'rows' => [],
            'here' => array_map(fn (Lane $lane): bool => $lane->isHere($noon, $first->format('Y-m-d')), $lanes),
        ];
    }

    /**
     * @param  array<string, Lane>  $lanes
     * @param  Collection<int, Plan>  $plans
     * @param  array<string, Viewer>  $viewers
     * @return list<Gap>
     */
    private static function gaps(array $lanes, Collection $plans, array $viewers): array
    {
        $drives = array_keys(array_filter($viewers, fn (Viewer $v): bool => $v->role === Role::Owner));
        $gaps = [];
        $when = [];
        foreach ($lanes as $id => $lane) {
            foreach ($lane->missingRides($plans) as ['plan' => $plan, 'edge' => $edge]) {
                $arrives = $edge === 'end';
                $local = $arrives ? ($plan->ends_local ?? $plan->starts_local) : $plan->starts_local;
                $hasTime = $arrives ? $plan->end_has_time : $plan->start_has_time;
                $place = ($arrives ? $plan->end_place : $plan->start_place) ?? ($plan->kind->value === 'train' ? 'the station' : 'the airport');
                $when[] = $local->format('Y-m-d H:i');
                $gaps[] = [
                    'plan_id' => $plan->id,
                    'edge' => $edge,
                    'name' => $lane->trip->traveler,
                    'message' => $lane->trip->traveler.' has no ride '.($arrives ? 'from ' : 'to ').$place.' on '.$local->format('l, M j').'.',
                    'detail' => $plan->kind->label().' '.($arrives ? 'arrives' : 'leaves').($hasTime ? ' at '.$local->format('g:i A') : ' that day').'.',
                    'can_drive' => $hasTime && array_diff($drives, [$id]) !== [],
                    'can_dismiss' => $viewers[$id]->canEdit(),
                ];
            }
        }
        array_multisort($when, $gaps);

        return $gaps;
    }

    private static function laneDetail(Lane $lane): string
    {
        $dates = self::range(CarbonImmutable::parse($lane->trip->starts_on), CarbonImmutable::parse($lane->trip->ends_on));
        $from = $lane->arrival?->start_place;

        return $from === null ? $dates : "From {$from}, {$dates}";
    }

    /** @param Collection<int, Trip> $trips */
    private static function dates(Collection $trips): ?string
    {
        $first = $trips->min('starts_on');
        $last = $trips->max('ends_on');

        return $first === null || $last === null ? null : self::range(CarbonImmutable::parse($first), CarbonImmutable::parse($last));
    }

    /** @param list<Lane> $lanes */
    private static function together(array $lanes): ?string
    {
        if (count($lanes) < 2) {
            return null;
        }
        $first = max(array_map(fn (Lane $l): string => $l->arrival === null ? $l->trip->starts_on->format('Y-m-d') : ($l->arrival->ends_local ?? $l->arrival->starts_local)->format('Y-m-d'), $lanes));
        $last = min(array_map(fn (Lane $l): string => ($l->departure->starts_local ?? $l->trip->ends_on)->format('Y-m-d'), $lanes));
        // The dates may touch although someone left before the last one arrived.
        $lastIn = max(array_map(fn (Lane $l): ?Carbon => $l->from(), $lanes));
        $firstOut = min(array_filter(array_map(fn (Lane $l): ?Carbon => $l->until(), $lanes)) ?: [null]);
        if ($first > $last || ($lastIn !== null && $firstOut !== null && $lastIn >= $firstOut)) {
            return null;
        }

        return $first === $last
            ? 'Everyone is together on '.CarbonImmutable::parse($first)->format('l, M j').'.'
            : 'Everyone is together from '.CarbonImmutable::parse($first)->format('l, M j').' to '.CarbonImmutable::parse($last)->format('l, M j').'.';
    }

    public static function range(CarbonImmutable $first, CarbonImmutable $last): string
    {
        return match (true) {
            $first->isSameDay($last) => $first->format('M j'),
            $first->isSameMonth($last) => $first->format('M j').' to '.$last->format('j'),
            default => $first->format('M j').' to '.$last->format('M j'),
        };
    }
}
