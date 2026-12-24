<?php

namespace App\Domain\Plans;

use Illuminate\Support\Carbon;

/**
 * Where to look up whether a flight is on time: its page for that day on FlightStats, which is free
 * and needs no key. The link says only the flight and its date.
 *
 * @phpstan-import-type PlanArray from PlanPresenter
 */
final class FlightStatus
{
    /** Airlines by the name people type, without "Airlines" or "Airways", and the code their flights carry. */
    private const AIRLINES = [
        'aer lingus' => 'EI', 'aeromexico' => 'AM', 'air canada' => 'AC', 'air china' => 'CA', 'air france' => 'AF', 'air india' => 'AI', 'air new zealand' => 'NZ',
        'alaska' => 'AS', 'all nippon' => 'NH', 'allegiant' => 'G4', 'american' => 'AA', 'ana' => 'NH', 'asiana' => 'OZ', 'austrian' => 'OS', 'avianca' => 'AV',
        'breeze' => 'MX', 'british' => 'BA', 'cathay pacific' => 'CX', 'china' => 'CI', 'china eastern' => 'MU', 'china southern' => 'CZ', 'copa' => 'CM',
        'delta' => 'DL', 'easyjet' => 'U2', 'emirates' => 'EK', 'etihad' => 'EY', 'eva' => 'BR', 'finnair' => 'AY', 'frontier' => 'F9', 'hawaiian' => 'HA',
        'iberia' => 'IB', 'icelandair' => 'FI', 'japan' => 'JL', 'jetblue' => 'B6', 'klm' => 'KL', 'korean' => 'KE', 'latam' => 'LA', 'lot' => 'LO', 'lufthansa' => 'LH',
        'norse atlantic' => 'N0', 'norwegian' => 'DY', 'porter' => 'PD', 'qantas' => 'QF', 'qatar' => 'QR', 'ryanair' => 'FR', 'sas' => 'SK', 'scandinavian' => 'SK',
        'singapore' => 'SQ', 'southwest' => 'WN', 'spirit' => 'NK', 'sun country' => 'SY', 'swiss' => 'LX', 'tap' => 'TP', 'tap air portugal' => 'TP', 'thai' => 'TG',
        'turkish' => 'TK', 'united' => 'UA', 'virgin atlantic' => 'VS', 'volaris' => 'Y4', 'vueling' => 'VY', 'westjet' => 'WS',
    ];

    /** Days before a flight that its page starts to be of use. */
    private const DAYS_BEFORE = 3;

    /** @param PlanArray $plan */
    public static function url(array $plan): ?string
    {
        $flight = self::isSoon($plan) ? self::flight($plan) : null;
        if ($flight === null) {
            return null;
        }
        [$code, $number] = explode(' ', $flight);
        $date = Carbon::parse($plan['start_date']);

        return "https://www.flightstats.com/v2/flight-tracker/{$code}/{$number}?".http_build_query(['year' => $date->year, 'month' => $date->month, 'date' => $date->day]);
    }

    /**
     * "UA 649", however the title writes it. Null when it does not say, or the airline is not known.
     *
     * @param  PlanArray  $plan
     */
    public static function flight(array $plan): ?string
    {
        if ($plan['kind'] !== PlanKind::Flight->value || preg_match('/^(.*?)\s*#?(\d{1,4})$/', trim($plan['title']), $parts) !== 1) {
            return null;
        }
        // "UA 649", "United 649", or "Flight 649" with the airline in its own field.
        $code = self::code($parts[1]) ?? self::code($plan['provider'] ?? '');

        return $code === null ? null : $code.' '.(int) $parts[2];
    }

    private static function code(string $airline): ?string
    {
        if (preg_match('/^(?=.*[A-Z])[A-Z0-9]{2}$/', $airline) === 1) {
            return $airline;
        }
        $name = trim((string) preg_replace('/\b(air ?lines?|airways|flight)\b/', '', mb_strtolower($airline)));

        return self::AIRLINES[$name] ?? null;
    }

    /** @param PlanArray $plan */
    private static function isSoon(array $plan): bool
    {
        $leaves = Carbon::parse($plan['start_date'], $plan['start_zone']);

        return now()->between($leaves->copy()->subDays(self::DAYS_BEFORE), Carbon::parse($plan['end_date'] ?? $plan['start_date'], $plan['end_zone'] ?? $plan['start_zone'])->addDays(2));
    }
}
