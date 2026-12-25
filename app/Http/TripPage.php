<?php

namespace App\Http;

use App\Domain\Access\Viewer;
use App\Domain\Trips\Itinerary;
use App\Domain\Trips\TripDays;
use App\Models\Traveler;

/**
 * What a trip's page needs, for someone on the trip and for anyone with its link.
 *
 * @phpstan-import-type View from Itinerary
 */
final class TripPage
{
    /**
     * @param  string  $base  the page's address
     * @param  mixed  $traveler  the id of the one traveler to show, if any
     * @return array{title: string, about: string, together: string|null, only: string|null, base: string, firstDay: string|null, view: View, props: array<string, mixed>}
     */
    public static function of(Viewer $viewer, string $base, mixed $traveler): array
    {
        $trip = $viewer->mustSee()->trip;
        $view = Itinerary::build($viewer);
        $days = TripDays::of($trip);
        $only = $trip->travelers->firstWhere('id', $traveler);
        $alone = $only === null && count($view['lanes']) === 1 ? $view['lanes'][0]['name'] : null;

        return [
            'title' => $trip->title,
            'about' => implode(' · ', array_filter([$alone, $trip->destination, self::dates($days)])),
            'together' => $view['together'],
            'only' => $only?->name,
            'base' => $base,
            'firstDay' => $days->first?->format('Y-m-d'),
            'view' => $view,
            'props' => [
                'page' => 'trip',
                'shared' => $viewer->isByLink(),
                'mail' => null,
                'id' => $trip->id,
                'base' => $base,
                'title' => $trip->title,
                'trip' => [
                    'title' => $trip->title,
                    'destination' => $trip->destination,
                    'starts_on' => $trip->starts_on?->format('Y-m-d'),
                    'ends_on' => $trip->ends_on?->format('Y-m-d'),
                    'show_confirmations' => $trip->show_confirmations,
                    'show_prices' => $trip->show_prices,
                ],
                'days' => ['first' => $days->first?->format('Y-m-d'), 'last' => $days->last?->format('Y-m-d')],
                'isOwner' => $viewer->isOwner(),
                'canEdit' => $viewer->canEdit(),
                'travelers' => $trip->travelers->map(fn (Traveler $t): array => ['id' => $t->id, 'name' => $t->name])->values()->all(),
                'me' => $viewer->traveler()?->id,
                'zone' => $view['zone'],
                'airports' => [],
                'itinerary' => ['lanes' => $view['lanes'], 'parts' => $view['parts'], 'open_items' => $view['open_items'], 'items' => $view['items'], 'slots' => $view['slots'], 'only' => $only?->id],
            ],
        ];
    }

    public static function dates(TripDays $days): ?string
    {
        if ($days->first === null || $days->last === null) {
            return null;
        }
        $range = Itinerary::range($days->first, $days->last);

        return $days->last->isSameYear(now()) ? $range : $range.', '.$days->last->format('Y');
    }
}
