<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanPresenter;
use App\Models\Plan;
use App\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * A trip day by day. With several travelers it also has a column for each, puts every plan across
 * the people it is for, and says who is there when and who has no ride yet. The number of queries
 * does not grow with travelers or plans. Every plan in it has been through PlanPresenter.
 *
 * @phpstan-import-type PlanArray from PlanPresenter
 *
 * @phpstan-type Row array{plan: PlanArray, column: int, span: int, everyone: bool, with: list<string>, here: list<bool>, lanes: list<string>}
 * @phpstan-type Block array{label: string, detail: string|null, rows: list<Row>, here: list<bool>}
 * @phpstan-type Gap array{plan_id: string, edge: 'end'|'start', message: string, detail: string, can_drive: bool, can_dismiss: bool}
 * @phpstan-type View array{lanes: list<array{id: string, name: string, detail: string, tone: int}>, blocks: list<Block>, gaps: list<Gap>, together: string|null}
 */
final class Itinerary
{
    /** @return View */
    public static function build(Viewer $viewer): array
    {
        $trip = $viewer->mustSee()->trip->loadMissing('travelers');
        $plans = $trip->plans()->with('travelers')->orderBy('starts_at')->orderBy('id')->get();
        $lanes = Lane::all($trip, $plans);
        $joined = array_keys($lanes);

        $covers = [];
        foreach ($plans as $plan) {
            $named = $plan->travelers->pluck('id')->all();
            $covers[$plan->id] = $named === [] ? $joined : array_values(array_intersect($joined, $named));
        }
        $order = LaneOrder::best($joined, array_values($covers));
        $ordered = array_map(fn (string $id): Lane => $lanes[$id], $order);

        $rowsByDay = [];
        foreach ($plans as $plan) {
            $rowsByDay[$plan->starts_local->format('Y-m-d')][] = self::row($plan, $viewer, $covers[$plan->id], $order, $lanes);
        }

        return [
            'lanes' => array_map(fn (Lane $lane): array => [
                'id' => $lane->traveler->id,
                'name' => $lane->traveler->name,
                'detail' => self::laneDetail($lane),
                // The colour follows the order people were added, so it stays put when columns move.
                'tone' => (int) array_search($lane->traveler->id, $joined, true) % 4 + 1,
            ], $ordered),
            'blocks' => self::blocks($rowsByDay, $ordered),
            'gaps' => array_map(fn (RideGap $gap): array => self::gap($gap, $viewer), RideGap::in($lanes)),
            'together' => self::together($trip, $ordered),
        ];
    }

    /**
     * Only what one traveler does, for reading as a list.
     *
     * @param  View  $view
     * @return View
     */
    public static function only(array $view, string $travelerId): array
    {
        foreach ($view['blocks'] as $i => $block) {
            $view['blocks'][$i]['rows'] = array_values(array_filter($block['rows'], fn (array $row): bool => in_array($travelerId, $row['lanes'], true)));
        }

        return $view;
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
            'with' => $adjacent ? [] : array_map(fn (string $id): string => $lanes[$id]->traveler->name, array_slice($covers, 1)),
            'here' => array_map(fn (string $id): bool => $lanes[$id]->isHere($at, $day), $order),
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

    /** @return Gap */
    private static function gap(RideGap $gap, Viewer $viewer): array
    {
        $local = $gap->local();
        $me = $viewer->traveler();
        $place = $gap->place() ?? ($gap->plan->kind->value === 'train' ? 'the station' : 'the airport');

        return [
            'plan_id' => $gap->plan->id,
            'edge' => $gap->edge,
            'message' => $gap->names().(count($gap->lanes) === 1 ? ' has' : ' have').' no ride '.($gap->arrives() ? 'from ' : 'to ').$place.' on '.$local->format('l, M j').'.',
            'detail' => $gap->plan->kind->label().' '.($gap->arrives() ? 'arrives' : 'leaves').($gap->hasTime() ? ' at '.$local->format('g:i A') : ' that day').'.',
            'can_drive' => $gap->hasTime() && $viewer->canEdit() && $me !== null && ! $gap->plan->travelers->contains('id', $me->id),
            'can_dismiss' => $viewer->canEdit(),
        ];
    }

    /** The days they are there, as far as their flights or own dates say. */
    private static function laneDetail(Lane $lane): string
    {
        $dates = self::range(Carbon::parse($lane->arrivesOn()), Carbon::parse($lane->leavesOn()));
        $from = $lane->arrival?->start_place;

        return $from === null ? $dates : "From {$from}, {$dates}";
    }

    /**
     * Nothing when everyone is there for the whole trip: the trip's dates already say so.
     *
     * @param  list<Lane>  $lanes
     */
    private static function together(Trip $trip, array $lanes): ?string
    {
        if (count($lanes) < 2) {
            return null;
        }
        $first = max(array_map(fn (Lane $l): string => $l->arrivesOn(), $lanes));
        $last = min(array_map(fn (Lane $l): string => $l->leavesOn(), $lanes));
        // The dates may touch although someone left before the last one arrived.
        $lastIn = max(array_map(fn (Lane $l): ?Carbon => $l->arrivesAt(), $lanes));
        $firstOut = min(array_filter(array_map(fn (Lane $l): ?Carbon => $l->leavesAt(), $lanes)) ?: [null]);
        if ($first > $last || ($lastIn !== null && $firstOut !== null && $lastIn >= $firstOut)
            || ($first <= $trip->starts_on->format('Y-m-d') && $last >= $trip->ends_on->format('Y-m-d'))) {
            return null;
        }

        return $first === $last
            ? 'Everyone is together on '.CarbonImmutable::parse($first)->format('l, M j').'.'
            : 'Everyone is together from '.CarbonImmutable::parse($first)->format('l, M j').' to '.CarbonImmutable::parse($last)->format('l, M j').'.';
    }

    public static function range(Carbon $first, Carbon $last): string
    {
        return match (true) {
            $first->isSameDay($last) => $first->format('M j'),
            $first->isSameMonth($last) => $first->format('M j').' to '.$last->format('j'),
            default => $first->format('M j').' to '.$last->format('M j'),
        };
    }
}
