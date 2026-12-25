<?php

namespace App\Domain\Plans;

use Illuminate\Support\Carbon;

/**
 * A flight, train or drive as its card shows it: where and when it leaves and arrives, and how long it takes.
 *
 * @phpstan-import-type PlanArray from PlanPresenter
 *
 * @phpstan-type End array{place: string, time: string|null, zone: string|null, day: string|null}
 * @phpstan-type LegArray array{from: End, to: End, duration: string|null}
 */
final class Leg
{
    /**
     * @param  PlanArray  $plan
     * @return LegArray|null null when it is not one, or does not say both places
     */
    public static function of(array $plan): ?array
    {
        if (! PlanKind::from($plan['kind'])->isJourney() || ($plan['start_place'] ?? '') === '' || ($plan['end_place'] ?? '') === '') {
            return null;
        }
        $leaves = self::moment($plan['start_date'], $plan['start_time'], $plan['start_zone']);
        $endZone = $plan['end_zone'] ?? $plan['start_zone'];
        $lands = self::moment($plan['end_date'], $plan['end_time'], $endZone);
        // As in PlanPresenter: zones only when they differ, a date only when the day changes.
        $zones = $leaves !== null && $lands !== null && PlanPresenter::zone($leaves, $plan['start_zone']) !== PlanPresenter::zone($lands, $endZone);
        $minutes = $leaves !== null && $lands !== null ? (int) $leaves->diffInMinutes($lands) : 0;

        return [
            'from' => ['place' => $plan['start_place'], 'time' => $leaves?->format('g:i A'), 'zone' => $zones ? PlanPresenter::zone($leaves, $plan['start_zone']) : null, 'day' => null],
            'to' => [
                'place' => $plan['end_place'], 'time' => $lands?->format('g:i A'), 'zone' => $zones ? PlanPresenter::zone($lands, $endZone) : null,
                'day' => $plan['end_date'] === null || $plan['end_date'] === $plan['start_date'] ? null : Carbon::parse($plan['end_date'])->format('D, M j'),
            ],
            'duration' => $minutes > 0 ? trim(($minutes >= 60 ? intdiv($minutes, 60).'h ' : '').($minutes % 60 === 0 ? '' : ($minutes % 60).'m')) : null,
        ];
    }

    /** Null when the time is not known. */
    private static function moment(?string $date, ?string $time, string $zone): ?Carbon
    {
        return $date === null || $time === null ? null : Carbon::parse("{$date} {$time}", $zone);
    }
}
