/** What a form can work out about a trip from one place to another, so nobody has to type it. */

type Airports = Map<string, string>;

let airports: Promise<Airports> | null = null;

/** Every airport's time zone. The list is only fetched once a form needs it. */
export function loadAirports(): Promise<Airports> {
  airports ??= import('./airports.json').then(({ default: zones }) => {
    const found: Airports = new Map();
    for (const [zone, codes] of Object.entries(zones)) {
      for (let at = 0; at < codes.length; at += 3) found.set(codes.slice(at, at + 3), zone);
    }

    return found;
  }).catch((problem: unknown) => {
    airports = null;
    throw problem;
  });

  return airports;
}

/** "ewr" or "Newark (EWR)" → "EWR". Null when there is no airport code. */
export function airportCode(place: string): string | null {
  const code = /^([a-z]{3})$/i.exec(place.trim())?.[1] ?? /\(([A-Z]{3})\)/.exec(place)?.[1];

  return code?.toUpperCase() ?? null;
}

/** The moment a clock in a zone shows this date and time. NaN when the zone or the date is not one. */
export function moment(date: string, time: string, zone: string): number {
  const local = Date.parse(`${date}T${time}Z`);
  try {
    const clock = new Intl.DateTimeFormat('en-US', { timeZone: zone, hourCycle: 'h23', year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric' });
    const ahead = (at: number) => {
      const part = Object.fromEntries(clock.formatToParts(at).map(({ type, value }) => [type, Number(value)]));

      return Date.UTC(part.year ?? 0, (part.month ?? 1) - 1, part.day, part.hour, part.minute) - at;
    };

    // The second look is for a clock change between the guess and the answer.
    return local - ahead(local - ahead(local));
  } catch {
    return Number.NaN;
  }
}

/** "06:59" → "6:59 AM", as the server writes times. */
export function clock(time: string): string {
  return new Date(`2000-01-01T${time}Z`).toLocaleTimeString('en-US', { timeZone: 'UTC', hour: 'numeric', minute: '2-digit' }).replace(/\s/, ' ');
}

export function addDays(date: string, days: number): string {
  const at = Date.parse(`${date}T00:00Z`);

  return Number.isNaN(at) ? date : new Date(at + days * 86_400_000).toISOString().slice(0, 10);
}

interface End { time: string; zone: string }

/**
 * The first date on which the end comes after the start: the next day for a red-eye, and the day
 * before for some flights across the date line. Right for anything shorter than a day.
 */
export function endDate(date: string, start: End, end: End): string {
  if (date === '' || start.time === '' || end.time === '') return date;
  const leaves = moment(date, start.time, start.zone);

  return [-1, 0, 1, 2].map((days) => addDays(date, days)).find((day) => moment(day, end.time, end.zone) > leaves) ?? date;
}

/** "same day", "next day", or the date. */
export function dayWords(start: string, end: string): string {
  if (end === start) return 'same day';
  if (end === addDays(start, 1)) return 'next day';

  return new Date(`${end}T00:00Z`).toLocaleDateString(undefined, { timeZone: 'UTC', weekday: 'short', month: 'short', day: 'numeric' });
}
