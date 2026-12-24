<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanPresenter;
use App\Models\Plan;
use App\Models\Traveler;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * A trip day by day. With several travelers it also has a column for each, puts every plan across
 * the people it is for, and says who is there when and who has no ride yet. The number of queries
 * does not grow with travelers or plans. Every plan in it has been through PlanPresenter.
 *
 * @phpstan-import-type PlanArray from PlanPresenter
 *
 * @phpstan-type Ride array{plan_id: string, edge: 'end'|'start', ride_id: string|null, title: string, detail: string, choice: string, driver_id: string|null, driver_name: string|null, route: string|null, drivers: list<array{id: string, name: string}>}
 * @phpstan-type Slot array{text: string, open: bool, who: string, ride: Ride|null, column: int, span: int, here: list<bool>, lanes: list<string>}
 * @phpstan-type Row array{plan: PlanArray, ride: Ride|null, before: list<Slot>, after: list<Slot>, column: int, span: int, everyone: bool, with: list<string>, here: list<bool>, lanes: list<string>}
 * @phpstan-type Block array{label: string, detail: string|null, rows: list<Row>, here: list<bool>}
 * @phpstan-type Gap array{plan_id: string, message: string, detail: string}
 * @phpstan-type View array{lanes: list<array{id: string, name: string, detail: string, tone: int}>, blocks: list<Block>, gaps: list<Gap>, zone: string|null, together: string|null}
 */
final class Itinerary
{
    /** @return View */
    public static function build(Viewer $viewer): array
    {
        $trip = $viewer->mustSee()->trip->loadMissing('travelers');
        $plans = $trip->plans()->with('travelers')->orderBy('starts_at')->orderBy('id')->get();
        $days = TripDays::fromPlans($trip, $plans);
        $lanes = Lane::all($trip, $plans, $days);
        $joined = array_keys($lanes);

        $covers = [];
        foreach ($plans as $plan) {
            $named = $plan->travelers->pluck('id')->all();
            $covers[$plan->id] = $named === [] ? $joined : array_values(array_intersect($joined, $named));
        }
        $order = LaneOrder::best($joined, array_values($covers));
        $ordered = array_map(fn (string $id): Lane => $lanes[$id], $order);

        $transfers = Transfer::all($lanes);
        $slots = self::slots($transfers, $viewer, $order, $lanes);
        $rides = [];
        foreach ($viewer->canEdit() ? $transfers : [] as $transfer) {
            if ($transfer->by !== null && $transfer->isSimple()) {
                $rides[$transfer->by->id] = self::ride($transfer, $viewer);
            }
        }

        $rowsByDay = [];
        foreach ($plans as $plan) {
            $rowsByDay[$plan->starts_local->format('Y-m-d')][] = self::row($plan, $viewer, $covers[$plan->id], $order, $lanes) + [
                'ride' => $rides[$plan->id] ?? null,
                'before' => $slots[$plan->id.'start'] ?? [],
                'after' => $slots[$plan->id.'end'] ?? [],
            ];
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
            'gaps' => array_map(self::gap(...), array_values(array_filter($transfers, fn (Transfer $t): bool => $t->isMissing(count($lanes))))),
            'zone' => self::zone($ordered),
            'together' => self::together($days, $ordered),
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
            $theirs = fn (array $item): bool => in_array($travelerId, $item['lanes'], true);
            $rows = array_values(array_filter($block['rows'], $theirs));
            foreach ($rows as $j => $row) {
                $rows[$j]['before'] = array_values(array_filter($row['before'], $theirs));
                $rows[$j]['after'] = array_values(array_filter($row['after'], $theirs));
            }
            $view['blocks'][$i]['rows'] = $rows;
        }

        return $view;
    }

    /**
     * @param  list<string>  $covers
     * @param  list<string>  $order
     * @param  array<string, Lane>  $lanes
     * @return array{plan: PlanArray, column: int, span: int, everyone: bool, with: list<string>, here: list<bool>, lanes: list<string>}
     */
    private static function row(Plan $plan, Viewer $viewer, array $covers, array $order, array $lanes): array
    {
        $across = self::across($covers, $order);
        $day = $plan->starts_local->format('Y-m-d');
        // A plan with no time counts as the middle of its day, so arrival morning is not "here".
        $at = $plan->start_has_time ? $plan->starts_at : $plan->starts_at->copy()->addHours(12);

        return $across + [
            'plan' => PlanPresenter::present($plan, $viewer),
            'everyone' => count($covers) === count($order) && count($order) > 1,
            'with' => $across['span'] === max(1, count($covers)) ? [] : array_map(fn (string $id): string => $lanes[$id]->traveler->name, array_slice($covers, 1)),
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
    private static function gap(Transfer $gap): array
    {
        $local = $gap->local();

        return [
            'plan_id' => $gap->plan->id,
            'message' => $gap->names().(count($gap->lanes) === 1 ? ' has' : ' have').' no ride '.($gap->arrives() ? 'from ' : 'to ').$gap->where().' on '.$local->format('l, M j').'.',
            'detail' => $gap->plan->kind->label().' '.($gap->arrives() ? 'arrives' : 'leaves').($gap->hasTime() ? ' at '.$local->format('g:i A') : ' that day').'.',
        ];
    }

    /** @return Ride how someone gets to their flight or from it, for whoever may change that */
    private static function ride(Transfer $transfer, Viewer $viewer): array
    {
        $on = $transfer->plan->travelers;
        $choice = $transfer->choice();

        return [
            'plan_id' => $transfer->plan->id,
            'edge' => $transfer->edge,
            'ride_id' => $transfer->by?->id,
            'title' => 'Ride '.($transfer->arrives() ? 'from ' : 'to ').$transfer->where(),
            'detail' => $transfer->names().' '.($transfer->arrives() ? 'arrives' : 'leaves').' on '.$transfer->local()->format('l, M j').($transfer->hasTime() ? ' at '.$transfer->local()->format('g:i A') : '').'.',
            'choice' => $choice,
            'driver_id' => $choice === 'driver' ? $transfer->drivers()->first()?->id : null,
            'driver_name' => $choice === 'other' ? $transfer->by?->provider : null,
            'route' => Transfer::route($transfer->by?->provider) ?: null,
            'drivers' => $on->isEmpty() ? [] : array_values($viewer->trip->travelers->whereNotIn('id', $on->pluck('id'))->map(fn (Traveler $t): array => ['id' => $t->id, 'name' => $t->name])->all()),
        ];
    }

    /**
     * The places on the itinerary where a ride could go, by flight and end. Someone who cannot edit
     * sees only those that are missing.
     *
     * @param  list<Transfer>  $transfers
     * @param  list<string>  $order
     * @param  array<string, Lane>  $lanes
     * @return array<string, list<Slot>>
     */
    private static function slots(array $transfers, Viewer $viewer, array $order, array $lanes): array
    {
        $slots = [];
        foreach ($transfers as $transfer) {
            if ($transfer->by !== null || (! $viewer->canEdit() && ! $transfer->isMissing(count($lanes)))) {
                continue;
            }
            $local = $transfer->local();
            $at = $transfer->arrives() ? ($transfer->plan->ends_at ?? $transfer->plan->starts_at) : $transfer->plan->starts_at;
            $at = $transfer->hasTime() ? $at->copy()->addMinutes($transfer->arrives() ? 1 : -1) : $at->copy()->addHours(12);
            $slots[$transfer->plan->id.$transfer->edge][] = self::across($transfer->riders(), $order) + [
                'text' => ($transfer->notNeeded() ? 'No ride needed ' : ($viewer->canEdit() ? 'Add ride ' : 'No ride yet ')).($transfer->arrives() ? 'from ' : 'to ').$transfer->where(),
                'open' => ! $transfer->notNeeded(),
                'who' => $transfer->names(),
                'ride' => $viewer->canEdit() ? self::ride($transfer, $viewer) : null,
                'here' => array_map(fn (string $id): bool => $lanes[$id]->isHere($at, $local->format('Y-m-d')), $order),
                'lanes' => $transfer->riders(),
            ];
        }

        return $slots;
    }

    /**
     * Where a card goes: across its people's columns when they are neighbours, else on the first.
     *
     * @param  list<string>  $covers
     * @param  list<string>  $order
     * @return array{column: int, span: int}
     */
    private static function across(array $covers, array $order): array
    {
        $columns = array_map(fn (string $id): int => (int) array_search($id, $order, true) + 1, $covers);
        $adjacent = $columns !== [] && max($columns) - min($columns) + 1 === count($columns);

        return ['column' => $columns === [] ? 1 : ($adjacent ? min($columns) : $columns[0]), 'span' => $adjacent ? count($columns) : 1];
    }

    /**
     * The time zone where the trip is: where people land, or else where they fly home from.
     *
     * @param  list<Lane>  $lanes
     */
    private static function zone(array $lanes): ?string
    {
        foreach ($lanes as $lane) {
            if ($lane->arrival !== null) {
                return $lane->arrival->end_zone ?? $lane->arrival->start_zone;
            }
        }

        return array_find($lanes, fn (Lane $lane): bool => $lane->departure !== null)?->departure?->start_zone;
    }

    /** The days they are there, as far as their flights or own dates say. */
    private static function laneDetail(Lane $lane): string
    {
        [$arrives, $leaves] = [$lane->arrivesOn(), $lane->leavesOn()];
        if ($arrives === null || $leaves === null) {
            return '';
        }
        $dates = self::range(Carbon::parse($arrives), Carbon::parse($leaves));
        $from = $lane->arrival?->start_place;

        return $from === null ? $dates : "From {$from}, {$dates}";
    }

    /**
     * Nothing when everyone is there for the whole trip: the trip's dates already say so.
     *
     * @param  list<Lane>  $lanes
     */
    private static function together(TripDays $days, array $lanes): ?string
    {
        if (count($lanes) < 2 || $days->first === null || $days->last === null) {
            return null;
        }
        $first = max(array_map(fn (Lane $l): string => (string) $l->arrivesOn(), $lanes));
        $last = min(array_map(fn (Lane $l): string => (string) $l->leavesOn(), $lanes));
        // The dates may touch although someone left before the last one arrived.
        $lastIn = max(array_map(fn (Lane $l): ?Carbon => $l->arrivesAt(), $lanes));
        $firstOut = min(array_filter(array_map(fn (Lane $l): ?Carbon => $l->leavesAt(), $lanes)) ?: [null]);
        if ($first > $last || ($lastIn !== null && $firstOut !== null && $lastIn >= $firstOut)
            || ($first <= $days->first->format('Y-m-d') && $last >= $days->last->format('Y-m-d'))) {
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
