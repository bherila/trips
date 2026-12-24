import type { PlanKind } from './types';

/** What a form can work out about a trip from one place to another, so nobody has to type it. */

/** Goes from one place to another with a time at each end (PlanKind::isJourney). */
export const isJourney = (kind: PlanKind) => kind === 'flight' || kind === 'train' || kind === 'drive';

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

export interface Airport { code: string; city: string; name: string; country: string }

let names: Promise<Airport[]> | null = null;

/** Every airport's name, to look one up. It is a larger list, fetched for a flight's form. */
export function loadAirportNames(): Promise<Airport[]> {
  names ??= import('./airport-names.json').then(({ default: lines }) => lines.map((line) => {
    const [code = '', city = '', name = '', country = ''] = line.split('|');

    return { code, city, name, country };
  })).catch((problem: unknown) => {
    names = null;
    throw problem;
  });

  return names;
}

/** "SFO - San Francisco" */
export function airportLabel({ code, city, name }: Airport): string {
  return `${code} - ${city || name}`;
}

/** Without accents, capitals or punctuation. */
const plain = (text: string) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();

/**
 * The airports whose code, city or name has this text in it, the likeliest first: the code itself, a
 * city of that name, the start of either, anywhere in them, then in the airport's name. Among those as likely,
 * `suggested` codes go first, and then the large airports, as the list has them.
 */
export function findAirports(airports: Airport[], text: string, suggested: string[] = []): Airport[] {
  const sought = plain(text);
  if (sought === '') return [];
  const rank = (airport: Airport) => {
    const [code, city] = [airport.code.toLowerCase(), plain(airport.city)];
    if (code === sought) return 0;
    if (city === sought) return 1;
    if (code.startsWith(sought) || city.startsWith(sought)) return 2;
    const [short, long] = [` ${code} ${city}`, ` ${plain(airport.name)}`];
    const at = [short.includes(` ${sought}`), short.includes(sought), long.includes(` ${sought}`), long.includes(sought)].indexOf(true);

    return at === -1 ? null : 3 + at;
  };

  return airports.flatMap((airport) => {
    const at = rank(airport);

    return at === null ? [] : [{ airport, at: at * 2 + (suggested.includes(airport.code) ? 0 : 1) }];
  }).toSorted((a, b) => a.at - b.at).slice(0, 20).map(({ airport }) => airport);
}

/** The airport this text can only mean: by its code, the one in that city, or the one it matches. */
export function onlyAirport(airports: Airport[], text: string): Airport | null {
  const sought = plain(text);
  const found = findAirports(airports, text);
  const first = found[0];
  if (first === undefined || first.code.toLowerCase() === sought) return first ?? null;
  const there = found.filter(({ city }) => plain(city) === sought);

  return there.length === 1 ? there[0] ?? null : found.length === 1 ? first : null;
}

/** The airport to leave from in a place someone named, "Salt Lake City, UT" or "SLC": its largest. Null when it has none. */
export function airportIn(airports: Airport[], place: string): Airport | null {
  const code = airportCode(place);
  const city = plain(place.split(',')[0] ?? '');

  return airports.find((airport) => airport.code === code) ?? airports.find((airport) => airport.city !== '' && plain(airport.city) === city) ?? null;
}

/**
 * The airports of a trip's flights, for the form to suggest at one end of another: those most used at
 * that end first.
 */
export function tripAirports(flights: { start_place: string | null; end_place: string | null }[], edge: 'start' | 'end'): string[] {
  const uses = new Map<string, number>();
  for (const flight of flights) {
    for (const [place, weight] of [[flight.start_place, edge === 'start' ? 100 : 1], [flight.end_place, edge === 'end' ? 100 : 1]] as const) {
      const code = airportCode(place ?? '');
      if (code !== null) uses.set(code, (uses.get(code) ?? 0) + weight);
    }
  }

  return [...uses].toSorted(([, a], [, b]) => b - a).map(([code]) => code);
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
