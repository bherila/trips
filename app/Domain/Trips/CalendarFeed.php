<?php

namespace App\Domain\Trips;

use App\Domain\Access\Viewer;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanPresenter;
use App\Models\Plan;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * A person's plans on a trip as an iCalendar file (RFC 5545, docs/CALENDAR.md): their own and those
 * for everyone, or all of them for someone who is not traveling. Its address works without signing
 * in, so it never has confirmation numbers, prices or notes.
 */
final class CalendarFeed
{
    /** Longest line in bytes, without the line break. */
    private const LINE = 75;

    public static function of(Viewer $viewer): string
    {
        $trip = $viewer->mustSee()->trip;
        $me = $viewer->traveler();
        $plans = $trip->plans()->with('travelers')->orderBy('starts_at')->orderBy('id')
            ->when($me !== null, fn (Builder $q) => $q->where(fn (Builder $mine) => $mine
                ->whereDoesntHave('travelers')->orWhereHas('travelers', fn (Builder $t) => $t->whereKey($me?->id))))
            ->get();
        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Trips//Trips//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH',
            'X-WR-CALNAME:'.self::text($trip->title),
            // How often to look again. Some apps, such as Google Calendar, decide for themselves.
            'REFRESH-INTERVAL;VALUE=DURATION:PT1H', 'X-PUBLISHED-TTL:PT1H',
        ];
        foreach ($plans as $plan) {
            array_push($lines, ...self::event($plan, $viewer));
        }
        $lines[] = 'END:VCALENDAR';

        return implode('', array_map(self::fold(...), $lines));
    }

    /** @return list<string> */
    private static function event(Plan $plan, Viewer $viewer): array
    {
        $shown = PlanPresenter::present($plan, $viewer);
        $changed = 'DTSTAMP:'.self::utc($plan->updated_at ?? $plan->starts_at);
        $url = route('trips.show', $viewer->trip);
        $about = array_filter([$shown['route'], $shown['provider'], $viewer->trip->title.': '.$url]);

        return [
            'BEGIN:VEVENT',
            'UID:'.strtolower($shown['id']).'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost'),
            $changed,
            ...self::times($plan, $shown['start_date'], $shown['end_date']),
            'SUMMARY:'.self::text($shown['title'].($plan->kind->isJourney() && $shown['route'] !== null ? ', '.$shown['route'] : '')),
            ...(($shown['start_place'] ?? $shown['end_place']) === null ? [] : ['LOCATION:'.self::text((string) ($shown['start_place'] ?? $shown['end_place']))]),
            'DESCRIPTION:'.self::text(implode("\n", $about)),
            'URL:'.$url,
            // A place to stay or a rental car does not make someone busy.
            'TRANSP:'.(in_array($plan->kind, [PlanKind::Lodging, PlanKind::Car], true) ? 'TRANSPARENT' : 'OPAQUE'),
            'END:VEVENT',
        ];
    }

    /**
     * Moments when the times are known, so every calendar shows them in its own time zone. Otherwise
     * whole days, of which the last is not included.
     *
     * @return list<string>
     */
    private static function times(Plan $plan, string $first, ?string $last): array
    {
        $manyDays = $last !== null && $last > $first;
        if (! $plan->start_has_time || ($manyDays && ! $plan->end_has_time)) {
            $day = fn (string $date): string => Carbon::parse($date)->format('Ymd');

            return ['DTSTART;VALUE=DATE:'.$day($first), 'DTEND;VALUE=DATE:'.Carbon::parse($manyDays ? $last : $first)->addDay()->format('Ymd')];
        }

        return [
            'DTSTART:'.self::utc($plan->starts_at),
            ...($plan->end_has_time && $plan->ends_at !== null && $plan->ends_at > $plan->starts_at ? ['DTEND:'.self::utc($plan->ends_at)] : []),
        ];
    }

    private static function utc(CarbonInterface $at): string
    {
        return $at->copy()->utc()->format('Ymd\THis\Z');
    }

    /** What people typed, so that it cannot end the line or the value. */
    private static function text(string $text): string
    {
        $clean = (string) preg_replace('/[^\P{Cc}\n]/u', ' ', str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", mb_scrub($text)));

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $clean);
    }

    /** Long lines go on in the next one after a space, never in the middle of a character. */
    private static function fold(string $line): string
    {
        $parts = [];
        while (strlen($line) > self::LINE) {
            $part = mb_strcut($line, 0, self::LINE, 'UTF-8');
            $parts[] = $part;
            $line = ' '.substr($line, strlen($part));
        }

        return implode("\r\n", [...$parts, $line])."\r\n";
    }
}
