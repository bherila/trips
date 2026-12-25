import { legOf, price, route, when } from '@/trips/card';
import { flightNumber, statusUrl } from '@/trips/flights';
import type { Item } from '@/trips/types';

/** A red-eye. */
const flight: Item = {
  plan: {
    id: 'p1', kind: 'flight', title: 'United 649', start_date: '2026-12-25', start_time: '22:35', start_zone: 'America/Los_Angeles', end_date: '2026-12-26', end_time: '06:59', end_zone: 'America/New_York',
    start_place: 'SFO', end_place: 'EWR', provider: null, confirmation: null, price_cents: null, currency: null, notes: null, travelers: [], follows: false, can_edit: true,
  },
  zones: ['PST', 'EST'], ride: null, version: null, starts_at: '2026-12-26T06:35:00Z', ends_at: '2026-12-26T11:59:00Z',
};
/** As it is while a change waits on this device. */
const waits = ({ zones: _, ...item }: Item): Item => item;
const change = (plan: Partial<Item['plan']>, more: Partial<Item> = {}): Item => ({ ...flight, ...more, plan: { ...flight.plan, ...plan } });

test('a flight shows its two ends and how long it takes', () => {
  expect(legOf(flight)).toEqual({
    from: { place: 'SFO', time: '10:35 PM', zone: 'PST', day: null },
    to: { place: 'EWR', time: '6:59 AM', zone: 'EST', day: 'Sat, Dec 26' },
    duration: '5h 24m',
  });
  expect(legOf(change({ start_time: null }))).toMatchObject({ from: { time: null, zone: null }, to: { time: '6:59 AM', zone: null }, duration: null });
  expect([change({ end_place: null }), change({ kind: 'ride' })].map(legOf)).toEqual([null, null]);
});

test('times say the zone only when it changes, and the date only when the day does', () => {
  expect(when(flight)).toBe('10:35 PM PST to Sat, Dec 26 6:59 AM EST');
  expect(when(change({ end_zone: 'America/Los_Angeles' }, { zones: ['PST', 'PST'] }))).toBe('10:35 PM to Sat, Dec 26 6:59 AM');
  expect(when(change({ end_date: '2026-12-25', end_time: null }))).toBe('10:35 PM PST');
  expect(when(change({ start_time: null, end_time: null }))).toBe('Until Sat, Dec 26');
  expect(when(change({ end_date: null, end_time: null, end_zone: null }, { ends_at: null }))).toBe('10:35 PM');
  // The server says what people call a zone. While a change waits here, the browser does what it can.
  const tokyo = change({ end_zone: 'Asia/Tokyo' }, { zones: ['PST', 'JST'] });
  expect([when(tokyo), when(waits(tokyo))]).toEqual(['10:35 PM PST to Sat, Dec 26 6:59 AM JST', '10:35 PM PST to Sat, Dec 26 6:59 AM UTC+9']);
  expect(when(waits(change({ end_zone: 'Mars/Olympus' })))).toBe('10:35 PM PST to Sat, Dec 26 6:59 AM');
});

test('places and prices', () => {
  expect([route(flight.plan), route({ ...flight.plan, start_place: null }), route({ ...flight.plan, start_place: null, end_place: null })]).toEqual(['SFO to EWR', 'EWR', null]);
  expect([price(flight.plan), price({ ...flight.plan, price_cents: 120450, currency: 'EUR' })]).toEqual([null, '1,204.50 EUR']);
});

test('a flight is known by its number however it is written', () => {
  const number = (plan: Partial<Item['plan']>) => flightNumber({ ...flight.plan, ...plan });
  expect(['United 649', 'UA 649', 'UA0649', 'United Airlines #649'].map((title) => number({ title }))).toEqual(['UA 649', 'UA 649', 'UA 649', 'UA 649']);
  expect([number({ title: 'Flight 649', provider: 'United' }), number({ title: 'JetBlue 12' })]).toEqual(['UA 649', 'B6 12']);
  expect([number({ title: 'Flight home' }), number({ title: 'Grandpa Air 7' }), number({ title: '649' }), number({ title: 'constructor 1' }), number({ kind: 'train' })]).toEqual([null, null, null, null, null]);
});

test('a flight links to its status from three days before until the day after it lands', () => {
  const url = 'https://www.flightstats.com/v2/flight-tracker/UA/649?year=2026&month=12&date=25';
  const at = (now: string) => statusUrl(flight.plan, Date.parse(now));
  expect(['2026-12-21T12:00Z', '2026-12-22T12:00Z', '2026-12-27T12:00Z', '2026-12-29T12:00Z'].map(at)).toEqual([null, url, url, null]);
  expect(statusUrl({ ...flight.plan, title: 'Flight home' }, Date.parse('2026-12-25T12:00Z'))).toBeNull();
});
