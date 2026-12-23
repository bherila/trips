<?php

namespace App\Domain\Plans;

use App\Models\Plan;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Turns a date, an optional time and a time zone into the stored columns, UTC copy included.
 * Nothing else writes those columns.
 */
final class PlanTimes
{
    /**
     * @param  array<string, mixed>  $input  start_date, start_time?, start_zone, end_date?, end_time?, end_zone?
     * @return array<string, mixed>
     */
    public static function columns(array $input): array
    {
        $startZone = (string) $input['start_zone'];
        [$startLocal, $startHasTime, $startUtc] = self::moment('start', (string) $input['start_date'], $input['start_time'] ?? null, $startZone);
        $columns = [
            'starts_local' => $startLocal, 'start_has_time' => $startHasTime, 'start_zone' => $startZone, 'starts_at' => $startUtc,
            'ends_local' => null, 'end_has_time' => false, 'end_zone' => null, 'ends_at' => null,
        ];
        if (! isset($input['end_date'])) {
            return $columns;
        }

        $endZone = (string) ($input['end_zone'] ?? $startZone);
        [$endLocal, $endHasTime, $endUtc] = self::moment('end', (string) $input['end_date'], $input['end_time'] ?? null, $endZone);
        $tooEarly = $startHasTime && $endHasTime ? $endUtc < $startUtc : substr($endLocal, 0, 10) < substr($startLocal, 0, 10);
        // A flight across the date line lands on an earlier date, so only full times can order it.
        if ($tooEarly) {
            throw ValidationException::withMessages(['end_date' => 'The end is before the start.']);
        }

        return ['ends_local' => $endLocal, 'end_has_time' => $endHasTime, 'end_zone' => $endZone, 'ends_at' => $endUtc] + $columns;
    }

    /** Moves a plan to start at a moment, keeping its zones and its length. */
    public static function startAt(Plan $plan, CarbonInterface $start): void
    {
        $length = $plan->ends_at === null ? null : (int) $plan->starts_at->diffInSeconds($plan->ends_at);
        [$plan->starts_at, $plan->starts_local] = self::copies($start, $plan->start_zone);
        if ($length !== null) {
            [$plan->ends_at, $plan->ends_local] = self::copies($start->copy()->addSeconds($length), $plan->end_zone ?? $plan->start_zone);
        }
    }

    /** @return array{Carbon, Carbon} the moment in UTC, and its wall-clock time in a zone */
    private static function copies(CarbonInterface $moment, string $zone): array
    {
        return [
            Carbon::instance($moment)->utc(),
            Carbon::parse($moment->copy()->setTimezone($zone)->format('Y-m-d H:i:s')),
        ];
    }

    /** @return array{string, bool, string} */
    private static function moment(string $edge, string $date, mixed $time, string $zone): array
    {
        $hasTime = is_string($time) && $time !== '';
        $local = $date.' '.($hasTime ? $time : '00:00').':00';
        $utc = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $local, $zone);
        if ($utc === null) {
            throw ValidationException::withMessages([$edge.'_date' => 'That date or time is not valid.']);
        }
        // PHP moves a time the clocks skip in spring to one that exists. Midnight of a date with no
        // time may be skipped too, and is only a placeholder.
        if ($hasTime && $utc->format('Y-m-d H:i:s') !== $local) {
            throw ValidationException::withMessages([$edge.'_time' => 'The clocks skip that time on this date. Choose another.']);
        }

        return [$local, $hasTime, $utc->utc()->format('Y-m-d H:i:s')];
    }
}
