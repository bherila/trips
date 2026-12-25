<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanPresenter;
use App\Domain\Plans\PlanVersion;
use App\Models\Plan;
use App\Models\Traveler;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * What a trip's page and AI apps show of it: its plans in order, who is there when, and where a ride
 * could go or is missing. The browser lays this out by day and column (resources/js/trips/days.ts,
 * docs/ITINERARY.md). The number of queries does not grow with travelers or plans. Every plan in it has
 * been through PlanPresenter.
 *
 * @phpstan-import-type PlanArray from PlanPresenter
 * @phpstan-import-type PartArray from Parts
 * @phpstan-import-type OpenItemArray from OpenItems
 *
 * @phpstan-type Ride array{plan_id: string, edge: 'end'|'start', ride_id: string|null, version: string, title: string, detail: string, choice: string, driver_id: string|null, driver_name: string|null, route: string|null, drivers: list<array{id: string, name: string}>}
 * @phpstan-type Slot array{plan_id: string, edge: 'end'|'start', text: string, open: bool, who: string, ride: Ride|null, travelers: list<string>}
 * @phpstan-type Item array{plan: PlanArray, zones: array{string, string}, leg: null, flight: null, status: null, ride: Ride|null, version: string|null, starts_at: string, ends_at: string|null}
 * @phpstan-type Edge array{at: string|null, on: string|null}
 * @phpstan-type LaneArray array{id: string, name: string, detail: string, from: Edge, until: Edge, homeward: bool}
 * @phpstan-type Gap array{plan_id: string, message: string, detail: string}
 * @phpstan-type View array{lanes: list<LaneArray>, parts: list<PartArray>, open_items: list<OpenItemArray>, items: list<Item>, slots: list<Slot>, gaps: list<Gap>, zone: string|null, together: string|null}
 */
final class Itinerary
{
    /** @return View */
    public static function build(Viewer $viewer): array
    {
        $trip = $viewer->mustSee()->trip->loadMissing(['travelers', 'parts.travelers', 'openItems.travelers']);
        $plans = $trip->plans()->with('travelers')->orderBy('starts_at')->orderBy('id')->get();
        $days = TripDays::fromPlans($trip, $plans);
        $lanes = Lane::all($trip, $plans, $days);
        $transfers = Transfer::all($lanes);
        $rides = [];
        foreach ($viewer->canEdit() ? $transfers : [] as $transfer) {
            if ($transfer->by !== null && $transfer->isSimple()) {
                $rides[$transfer->by->id] = self::ride($transfer, $viewer);
            }
        }

        return [
            'lanes' => array_values(array_map(self::lane(...), $lanes)),
            'parts' => Parts::of($trip),
            'open_items' => OpenItems::of($viewer),
            'items' => array_map(fn (Plan $plan): array => self::item($plan, $viewer, $rides[$plan->id] ?? null), array_values($plans->all())),
            'slots' => self::slots($transfers, $viewer, count($lanes)),
            'gaps' => array_map(self::gap(...), array_values(array_filter($transfers, fn (Transfer $t): bool => $t->isMissing(count($lanes))))),
            'zone' => self::zone(array_values($lanes)),
            'together' => self::together($days, array_values($lanes)),
        ];
    }

    /**
     * A traveler, and the moments and days between which they are there.
     *
     * @return LaneArray
     */
    private static function lane(Lane $lane): array
    {
        $from = array_filter([$lane->arrivesOn(), $lane->startsOn?->format('Y-m-d')]);
        $until = array_filter([$lane->leavesOn(), $lane->endsOn?->format('Y-m-d')]);

        return [
            'id' => $lane->traveler->id,
            'name' => $lane->traveler->name,
            'detail' => self::laneDetail($lane),
            'from' => ['at' => $lane->arrivesAt()?->toIso8601ZuluString(), 'on' => $from === [] ? null : max($from)],
            'until' => ['at' => $lane->leavesAt()?->toIso8601ZuluString(), 'on' => $until === [] ? null : min($until)],
            'homeward' => $lane->isHomeward(),
        ];
    }

    /**
     * @param  Ride|null  $ride
     * @return Item
     */
    private static function item(Plan $plan, Viewer $viewer, ?array $ride): array
    {
        return [
            'plan' => PlanPresenter::present($plan, $viewer),
            // The browser writes the rest of a card (card.ts), but does not know what people call every zone.
            'zones' => [PlanPresenter::zone($plan->starts_at, $plan->start_zone), PlanPresenter::zone($plan->ends_at ?? $plan->starts_at, $plan->end_zone ?? $plan->start_zone)],
            // For a page that was opened before the browser worked these out itself. Not used since.
            'leg' => null, 'flight' => null, 'status' => null,
            'ride' => $ride,
            'version' => $viewer->canEdit() ? PlanVersion::of($plan) : null,
            'starts_at' => $plan->starts_at->toIso8601ZuluString(),
            'ends_at' => $plan->ends_at?->toIso8601ZuluString(),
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
            'version' => $transfer->version(),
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
     * The places where a ride could go, by flight and end. Someone who cannot edit sees only those
     * that are missing.
     *
     * @param  list<Transfer>  $transfers
     * @return list<Slot>
     */
    private static function slots(array $transfers, Viewer $viewer, int $travelers): array
    {
        $slots = [];
        foreach ($transfers as $transfer) {
            if ($transfer->by !== null || (! $viewer->canEdit() && ! $transfer->isMissing($travelers))) {
                continue;
            }
            $slots[] = [
                'plan_id' => $transfer->plan->id,
                'edge' => $transfer->edge,
                'text' => ($transfer->notNeeded() ? 'No ride needed ' : ($viewer->canEdit() ? 'Add ride ' : 'No ride yet ')).($transfer->arrives() ? 'from ' : 'to ').$transfer->where(),
                'open' => ! $transfer->notNeeded(),
                'who' => $transfer->names(),
                'ride' => $viewer->canEdit() ? self::ride($transfer, $viewer) : null,
                'travelers' => $transfer->riders(),
            ];
        }

        return $slots;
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
