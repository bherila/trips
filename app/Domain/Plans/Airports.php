<?php

namespace App\Domain\Plans;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

/**
 * Whether a flight's airports exist and its time zones are theirs, by the list the plan form uses
 * (scripts/airports/build.py). The form only warns, because the person can see both. A program gets a
 * mistake it can put right, and what a model read in an email is corrected.
 */
final class Airports
{
    /** @var array<string, string>|null */
    private static ?array $zones = null;

    /** "ewr" or "Newark (EWR)" → "EWR", whether or not there is such an airport. As airportCode() in legs.ts. */
    public static function code(?string $place): ?string
    {
        return match (true) {
            $place === null => null,
            preg_match('/^\s*([a-z]{3})\s*$/iD', $place, $found) === 1, preg_match('/\(([A-Z]{3})\)/', $place, $found) === 1 => strtoupper($found[1]),
            default => null,
        };
    }

    /** The time zone of an airport, or null when there is none with this code. */
    public static function zone(?string $code): ?string
    {
        return $code === null ? null : (self::zones()[$code] ?? null);
    }

    /**
     * A program's plan, with its codes in capitals and an arrival time zone it left out. Only what
     * it sets or changes is checked, so an older plan can still get a note.
     *
     * @param  array<string, mixed>  $plan  validated by App\Http\Requests\PlanRequest
     * @param  array<string, mixed>|null  $before  the saved plan, as PlanRequest::of() gives it
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function checked(array $plan, ?array $before = null): array
    {
        if (($plan['kind'] ?? null) !== PlanKind::Flight->value) {
            return $plan;
        }
        // Both, or an older "sfo" would count as a change.
        [$plan, $before] = [self::capitals($plan), $before === null ? null : self::capitals($before)];
        $changed = fn (string ...$fields): bool => $before === null || array_any($fields, fn (string $field): bool => ($plan[$field] ?? null) !== ($before[$field] ?? null));
        $mistakes = [];
        foreach (['start', 'end'] as $edge) {
            $place = $plan["{$edge}_place"] ?? null;
            $code = self::code($place);
            $zone = self::zone($code);
            if ($place !== null && $zone === null) {
                if ($changed('kind', "{$edge}_place")) {
                    $mistakes["{$edge}_place"] = ($code === null ? 'Use the three-letter code of the airport, such as EWR.' : "No airport has the code {$code}.").' If you do not know it, leave this out and say so.';
                }
            } elseif ($zone !== null && $changed('kind', "{$edge}_place", "{$edge}_zone") && ! self::agrees($plan, $edge, $zone)) {
                if ($edge === 'end' && ($plan['end_zone'] ?? null) === null) {
                    $plan['end_zone'] = $zone;
                } else {
                    $mistakes["{$edge}_zone"] = "{$code} is in the time zone {$zone}. Send that, with the local time there, or correct the airport.";
                }
            }
        }

        return $mistakes === [] ? $plan : throw ValidationException::withMessages($mistakes);
    }

    /**
     * A flight read in an email, on its airports' clocks: the times in it are local.
     *
     * @param  array<string, mixed>  $plan  anything wrong in it is already null
     * @return array<string, mixed>
     */
    public static function corrected(array $plan): array
    {
        if (($plan['kind'] ?? null) !== PlanKind::Flight->value) {
            return $plan;
        }
        $plan = self::capitals($plan);
        foreach (['start', 'end'] as $edge) {
            $zone = self::zone(self::code($plan["{$edge}_place"] ?? null));
            if ($zone !== null && ($plan["{$edge}_date"] ?? null) !== null && ! self::agrees($plan, $edge, $zone)) {
                $plan["{$edge}_zone"] = $zone;
            }
        }

        return $plan;
    }

    /**
     * Whether an end's clock shows what the airport's does: Toronto will do for Newark.
     *
     * @param  array<string, mixed>  $plan
     */
    private static function agrees(array $plan, string $edge, string $zone): bool
    {
        $date = $plan["{$edge}_date"] ?? null;
        if ($date === null) {
            return true;
        }
        $given = $plan["{$edge}_zone"] ?? $plan['start_zone'] ?? null;
        if ($given === null) {
            return false;
        }
        $moment = $date.' '.($plan["{$edge}_time"] ?? '12:00');
        $offset = fn (string $name): int => (new DateTimeImmutable($moment, new DateTimeZone($name)))->getOffset();

        return $offset($given) === $offset($zone);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private static function capitals(array $plan): array
    {
        foreach (['start_place', 'end_place'] as $field) {
            $place = $plan[$field] ?? null;
            if (is_string($place) && strlen(trim($place)) === 3 && self::zone(self::code($place)) !== null) {
                $plan[$field] = self::code($place);
            }
        }

        return $plan;
    }

    /** @return array<string, string> */
    private static function zones(): array
    {
        if (self::$zones === null) {
            self::$zones = [];
            foreach (json_decode((string) file_get_contents(resource_path('js/trips/airports.json')), true, flags: JSON_THROW_ON_ERROR) as $zone => $codes) {
                self::$zones += array_fill_keys(str_split($codes, 3), $zone);
            }
        }

        return self::$zones;
    }
}
