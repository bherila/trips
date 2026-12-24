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

export interface Airport { code: string; city: string; name: string; country: string }

let names: Promise<Airport[]> | null = null;

/** Every airport's name, to look one up. It is a larger list, fetched when someone types a place. */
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

/** "Paris, Charles de Gaulle International Airport (CDG)" */
export function airportLabel({ code, city, name }: Airport): string {
  return `${city === '' || plain(name).includes(plain(city)) ? name : `${city}, ${name}`} (${code})`;
}

const plain = (text: string) => text.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase().replace(/[^\p{L}\p{N}]+/gu, ' ').trim();

/** The airports someone may mean, the likeliest first: by code, then the city, then any word of the name. */
export function findAirports(airports: Airport[], text: string): Airport[] {
  const sought = plain(text);
  if (sought.length < 2) return [];
  const rank = (airport: Airport) => {
    if (airport.code.toLowerCase() === sought) return 0;
    const city = plain(airport.city);
    const main = airport.name.includes('International') ? 0 : 1;
    if (city === sought) return 1 + main;
    if (city.startsWith(sought)) return 3 + main;

    return ` ${city} ${plain(airport.name)}`.includes(` ${sought}`) ? 5 + main : null;
  };

  return airports.flatMap((airport) => {
    const at = rank(airport);

    return at === null ? [] : [{ airport, at }];
  }).toSorted((a, b) => a.at - b.at).slice(0, 20).map(({ airport }) => airport);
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
