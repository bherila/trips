<?php

namespace App\Domain\Plans;

use App\Domain\Access\Viewer;
use App\Models\Plan;
use App\Models\Trip;
use Illuminate\Support\Carbon;

/**
 * The only way a plan leaves the database. Someone who can change the trip sees everything.
 * Anyone else sees the confirmation number and price only if the trip's owner shows them.
 *
 * @phpstan-type PlanArray array{id: string, trip_id: string|null, merged_trip_id: string|null, kind: string, kind_label: string, title: string, start_date: string, start_time: string|null, start_zone: string, end_date: string|null, end_time: string|null, end_zone: string|null, when: string, day: string, route: string|null, start_place: string|null, end_place: string|null, provider: string|null, confirmation: string|null, price: string|null, price_cents: int|null, currency: string|null, notes: string|null, travelers: list<string>, traveler_names: list<string>, follows: bool, can_edit: bool}
 */
final class PlanPresenter
{
    /** @return PlanArray */
    public static function present(Plan $plan, Viewer $viewer): array
    {
        $all = $viewer->canEdit();
        $trip = $viewer->subject;
        $showConfirmation = $all || ($trip instanceof Trip && $trip->show_confirmations);
        $showPrice = $all || ($trip instanceof Trip && $trip->show_prices);
        $places = array_values(array_filter([$plan->start_place, $plan->end_place], fn (?string $place): bool => $place !== null && $place !== ''));

        return [
            'id' => $plan->id,
            'trip_id' => $plan->trip_id,
            'merged_trip_id' => $plan->merged_trip_id,
            'kind' => $plan->kind->value,
            'kind_label' => $plan->kind->label(),
            'title' => $plan->title,
            'start_date' => $plan->starts_local->format('Y-m-d'),
            'start_time' => $plan->start_has_time ? $plan->starts_local->format('H:i') : null,
            'start_zone' => $plan->start_zone,
            'end_date' => $plan->ends_local?->format('Y-m-d'),
            'end_time' => $plan->end_has_time ? $plan->ends_local?->format('H:i') : null,
            'end_zone' => $plan->end_zone,
            'when' => self::when($plan),
            'day' => $plan->starts_local->format('Y-m-d'),
            'route' => $places === [] ? null : implode(' to ', $places),
            'start_place' => $plan->start_place,
            'end_place' => $plan->end_place,
            'provider' => $plan->provider,
            'confirmation' => $showConfirmation ? $plan->confirmation : null,
            'price' => $showPrice && $plan->price_cents !== null ? number_format($plan->price_cents / 100, 2).' '.($plan->currency ?? 'USD') : null,
            'price_cents' => $showPrice ? $plan->price_cents : null,
            'currency' => $showPrice ? $plan->currency : null,
            'notes' => $plan->notes,
            'travelers' => array_values($plan->travelers->map(fn (Trip $t): string => $t->id)->all()),
            'traveler_names' => array_values($plan->travelers->map(fn (Trip $t): string => $t->traveler)->all()),
            'follows' => $plan->follows_plan_id !== null,
            'can_edit' => $all,
        ];
    }

    /** "8:00 AM PST to 4:25 PM EST"; zones only when they differ, dates only when the day changes. */
    private static function when(Plan $plan): string
    {
        $zones = $plan->end_zone !== null && self::zone($plan->starts_at, $plan->start_zone) !== self::zone($plan->ends_at ?? $plan->starts_at, $plan->end_zone);
        $start = $plan->start_has_time ? $plan->starts_local->format('g:i A').($zones ? ' '.self::zone($plan->starts_at, $plan->start_zone) : '') : '';
        if ($plan->ends_local === null || $plan->ends_at === null) {
            return $start;
        }
        $sameDay = $plan->ends_local->isSameDay($plan->starts_local);
        $end = trim(($sameDay ? '' : $plan->ends_local->format('D, M j').' ').($plan->end_has_time ? $plan->ends_local->format('g:i A').($zones ? ' '.self::zone($plan->ends_at, (string) $plan->end_zone) : '') : ''));

        return match (true) {
            $end === '' => $start,
            $start === '' => 'Until '.$end,
            default => $start.' to '.$end,
        };
    }

    private static function zone(Carbon $at, string $zone): string
    {
        $name = $at->copy()->setTimezone($zone)->format('T');

        // Zones without letters ("+03") read better as an offset from UTC.
        return ctype_alpha($name) ? $name : 'UTC'.$name;
    }
}
