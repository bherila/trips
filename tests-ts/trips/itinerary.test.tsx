import { act, fireEvent, render, screen, within } from '@testing-library/react';

import { bestOrder, layOut } from '@/trips/days';
import { Itinerary } from '@/trips/Itinerary';
import { alsoOn, wayBack } from '@/trips/quick';
import type { Item, ItineraryData, Lane, RideSlot } from '@/trips/types';

beforeEach(() => { jest.spyOn(Date, 'now').mockReturnValue(Date.parse('2026-12-19T00:00Z')); });
afterEach(() => { jest.restoreAllMocks(); });

const lane = (name: string, more: Partial<Lane> = {}): Lane => ({ id: name[0]!.toLowerCase(), name, detail: '', from: { at: null, on: '2026-12-20' }, until: { at: null, on: '2026-12-30' }, homeward: false, ...more });
const [william, mary, katherine, jack] = [lane('William'), lane('Mary'), lane('Katherine'), lane('Jack')];

/** A plan with its times in UTC. "wm" is for William and Mary; none is for everyone. */
function item(title: string, who: string, start: string, end: string | null = null, places: [string, string] | null = null, more: Partial<Item['plan']> = {}): Item {
  const [startDate = '', startTime = null] = start.split(' ');
  const [endDate = null, endTime = null] = end?.split(' ') ?? [];
  const at = (date: string, time: string | null) => `${date}T${time ?? '00:00'}:00Z`;

  return {
    plan: {
      id: title, kind: places ? 'flight' : 'event', title, start_date: startDate, start_time: startTime, start_zone: 'UTC', end_date: endDate, end_time: endTime, end_zone: null,
      start_place: places?.[0] ?? null, end_place: places?.[1] ?? null, provider: null, confirmation: null, price_cents: null, currency: null, notes: null, travelers: who.split(''), follows: false,
      can_edit: true, ...more,
    },
    ride: null, version: null, starts_at: at(startDate, startTime), ends_at: endDate === null ? null : at(endDate, endTime),
  };
}

const data = (lanes: Lane[], items: Item[], more: Partial<ItineraryData> = {}): ItineraryData => ({ lanes, items: items.toSorted((a, b) => (a.starts_at < b.starts_at ? -1 : 1)), slots: [], only: null, ...more });

/** Each day's columns, with "*" where the names are said again. */
const heads = (trip: ItineraryData) => layOut(trip).filter(({ entries }) => entries.length > 0)
  .map((day) => `${day.regrouped ? '*' : ''}${day.key.slice(8)} ${day.columns.map(({ lanes }) => lanes.map(({ id }) => id).join('')).join(' ')}`);

const out = item('Out', 'wm', '2026-12-20 09:00', '2026-12-20 12:00', ['SFO', 'EWR']);
const theirs = item('Theirs', 'kj', '2026-12-21 09:00', '2026-12-21 12:00', ['DEN', 'EWR']);
const dinner = item('Dinner', '', '2026-12-24 18:00');
const everyone = [william, mary, katherine, jack];

test('people on the same flight share a column, and a plan for everyone goes across', () => {
  const trip = data(everyone, [out, theirs, dinner]);
  expect(heads(trip)).toEqual(['20 wm kj', '21 wm kj', '24 wm kj']);
  const entries = layOut(trip).flatMap((day) => day.entries);
  expect(entries.map(({ column, span, everyone: all, named }) => [column, span, all, named])).toEqual([[1, 1, false, false], [2, 1, false, false], [1, 2, true, false]]);
});

test('a plan for one of them stays in their column and says whose it is', () => {
  const lunch = layOut(data(everyone, [out, theirs, item('Lunch', 'm', '2026-12-22 12:00')])).at(-1)!.entries[0]!;
  expect([lunch.column, lunch.span, lunch.named, lunch.who]).toEqual([1, 1, true, 'Mary']);
});

test('they split up on the day one of them leaves, and the names are said again only then', () => {
  const home = item('William home', 'w', '2026-12-27 17:00', '2026-12-27 23:00', ['EWR', 'SFO']);
  const later = item('Mary home', 'm', '2026-12-28 17:00', '2026-12-28 23:00', ['EWR', 'SFO']);
  const breakfast = item('Breakfast', '', '2026-12-27 08:00');
  expect(heads(data(everyone, [out, theirs, dinner, breakfast, home, later]))).toEqual(['20 wm kj', '21 wm kj', '24 wm kj', '*27 w m kj', '28 w m kj']);
});

test('someone who leaves with others joins them on the day of that flight', () => {
  const home = [item('William home', 'w', '2026-12-27 17:00', '2026-12-27 23:00', ['EWR', 'SFO']), item('Theirs home', 'mkj', '2026-12-28 12:00', '2026-12-28 16:00', ['EWR', 'DEN'])];
  expect(heads(data(everyone, [out, theirs, ...home]))).toEqual(['20 wm kj', '21 wm kj', '*27 w m kj', '*28 w mkj']);
});

test('people who meet at a connection are together from the next day', () => {
  const legs = [
    item('W to ORD', 'w', '2026-12-20 06:00', '2026-12-20 09:00', ['SFO', 'ORD']),
    item('M to ORD', 'm', '2026-12-20 07:00', '2026-12-20 09:30', ['LAX', 'ORD']),
    item('Both', 'wm', '2026-12-20 11:00', '2026-12-20 14:00', ['ORD', 'EWR']),
  ];
  const trip = data([william, mary], [...legs, dinner]);
  expect(heads(trip)).toEqual(['20 w m', '*24 wm']);
  expect(layOut(trip)[0]!.entries[2]).toMatchObject({ column: 1, span: 2, named: false });
  // The quiet days between keep the old columns, so the names come back with the next plan.
  expect(layOut(trip)[1]).toMatchObject({ label: 'Mon to Wed', detail: 'Dec 21 to 23', regrouped: false });
});

test('people who booked the same flight separately are together, each with their own card', () => {
  const at = ['2026-12-20 09:00', '2026-12-20 12:00'] as const;
  const theirs = (title: string, who: string, more: Partial<Item['plan']> = {}, places: [string, string] = ['SFO', 'EWR']) => item(title, who, ...at, places, { id: who, ...more });
  const his = theirs('United 649', 'w', { confirmation: 'AAA111' });
  const hers = theirs('UA649', 'm', { confirmation: 'BBB222', start_time: '09:05' }, ['San Francisco (SFO)', 'ewr']);
  const trip = data([william, mary], [his, hers, dinner]);
  expect(heads(trip)).toEqual(['20 wm', '24 wm']);
  expect(layOut(trip)[0]!.entries.map(({ who, named, column }) => [who, named, column])).toEqual([['William', true, 1], ['Mary', true, 1]]);

  // Two places for a ride in one column say whose they are.
  const slots = (['w', 'm'] as const).map((id): RideSlot => ({ plan_id: id, edge: 'end', text: 'Add ride from EWR', open: true, who: id, ride: null, travelers: [id] }));
  const { container } = render(<Itinerary base='/trips/t1' data={{ ...trip, slots }} />);
  expect([...container.querySelectorAll('.lane-slot .plan-who-named')].map((who) => who.textContent)).toEqual(['w: ', 'm: ']);

  // Someone with a plan of their own for a flight that is also there for everyone.
  expect(heads(data([william, mary], [theirs('United 649', ''), hers]))).toEqual(['20 wm']);
  // A train, or an airline that is not in the list.
  const amtrak = (who: string, title: string, provider: string | null = null) => theirs(title, who, { kind: 'train', provider }, ['NYP', 'WAS']);
  expect(heads(data([william, mary], [amtrak('w', 'Amtrak 171'), amtrak('m', 'Train 171', 'Amtrak')]))).toEqual(['20 wm']);

  const others = [
    theirs('United 650', 'm'),
    theirs('Delta 649', 'm'),
    theirs('United 649', 'm', {}, ['SFO', 'ORD']),
    theirs('United 649', 'm', { start_date: '2026-12-21' }),
    theirs('United 649', 'm', { end_place: null }),
    theirs('Flight home', 'm'),
  ];
  for (const other of others) expect(layOut(data([william, mary], [his, other, dinner])).at(-1)!.columns).toHaveLength(2);
  expect(layOut(data([william, mary], [theirs('Flight home', 'w'), theirs('Flight home', 'm'), dinner])).at(-1)!.columns).toHaveLength(2);
});

test('a side trip that ends where it began brings someone back', () => {
  const side = [item('To Boston', 'w', '2026-12-22 09:00', '2026-12-22 13:00', ['EWR', 'BOS']), item('Back', 'w', '2026-12-23 22:00', '2026-12-24 01:00', ['BOS', 'EWR'])];
  const brunch = item('Brunch', '', '2026-12-25 11:00');
  expect(heads(data([william, mary], [out, ...side, brunch]))).toEqual(['20 wm', '*22 w m', '23 w m', '24 w m', '*25 wm']);
});

const drive = (who: string, start: string, end: string, places: [string, string]) => item(`Drive to ${places[1]} (${who})`, who, start, end, places, { kind: 'drive' });

/** William flies in and out of different places. The others drive there, Mary after a flight, and Jack drives home early. */
const roadTrip = [
  item('Flight 1', 'm', '2026-12-20 09:00', '2026-12-20 12:00', ['EWR', 'DEN'], { provider: 'United' }),
  drive('kjm', '2026-12-21 09:00', '2026-12-21 12:00', ['Denver', 'Vail']),
  item('Ski day', 'kjm', '2026-12-21 13:00'),
  drive('kjm', '2026-12-22 09:00', '2026-12-22 12:00', ['Vail', 'Aspen']),
  item('Flight 2', 'w', '2026-12-22 09:00', '2026-12-22 12:30', ['SFO', 'ASE'], { provider: 'United' }),
  item('Dinner', '', '2026-12-23 18:00'),
  drive('j', '2026-12-26 09:00', '2026-12-26 13:00', ['Aspen', 'Denver']),
  drive('wmk', '2026-12-26 10:00', '2026-12-26 17:00', ['Aspen', 'Salt Lake City']),
  item('Museum', 'wmk', '2026-12-27 11:00'),
];

test('people in one car share a column, and those in another do not', () => {
  const trip = data(everyone, roadTrip);
  expect(heads(trip)).toEqual(['20 w m kj', '*21 w mkj', '22 w mkj', '23 w mkj', '*26 wmk j', '27 wmk j']);
  const home = item('Flight 3', 'w', '2026-12-29 15:00', '2026-12-29 17:00', ['SLC', 'SFO'], { provider: 'United' });
  expect(heads(data(everyone, [...roadTrip, home])).at(-1)).toBe('*29 w mk j');
});

test('two cars that set out together are two drives', () => {
  const [one, other] = [drive('w', '2026-12-20 09:00', '2026-12-20 12:00', ['Denver', 'Aspen']), drive('m', '2026-12-20 09:00', '2026-12-20 12:00', ['Denver', 'Aspen'])];
  const named = (car: Item, id: string): Item => ({ ...car, plan: { ...car.plan, id, title: 'Drive on I 70' } });
  expect(heads(data([william, mary], [named(one, 'a'), named(other, 'b')]))).toEqual(['20 w m']);
});

test('people without a flight each have a column, and one flight for everyone makes one', () => {
  expect(heads(data([william, mary], [dinner]))).toEqual(['24 w m']);
  expect(heads(data([william, mary], [item('Out', '', '2026-12-20 09:00', '2026-12-20 12:00', ['SFO', 'EWR'])]))).toEqual(['20 wm']);
});

test('a red-eye is on the day it leaves, and lands on the next with the ride from there', () => {
  const redEye = item('United 649', 'w', '2026-12-25 22:35', '2026-12-26 06:59', ['SFO', 'EWR']);
  const slot = (edge: 'start' | 'end', text: string): RideSlot => ({ plan_id: 'United 649', edge, text, open: true, who: 'William', ride: null, travelers: ['w'] });
  const landed = lane('William', { from: { at: '2026-12-26T06:59:00Z', on: '2026-12-26' } });
  const breakfast = item('Early breakfast', 'm', '2026-12-26 06:00');
  const days = layOut(data([landed, mary], [redEye, breakfast], { slots: [slot('start', 'to'), slot('end', 'from')] }));
  expect(days.map((day) => [day.label, day.entries.map((entry) => (entry.is === 'slot' ? entry.slot.text : `${entry.is} ${entry.item.plan.title}`)), day.entries.map(({ here }) => here[0])])).toEqual([
    ['Fri, Dec 25', ['to', 'plan United 649'], [false, false]],
    ['Sat, Dec 26', ['plan Early breakfast', 'landing United 649', 'from'], [false, true, true]],
  ]);
});

test('a flight that lands the same day, or the day before across the date line, stays one card', () => {
  const west = item('West', 'w', '2026-12-25 22:00', '2026-12-25 11:00', ['AKL', 'LAX']);
  const back = item('To Hawaii', 'w', '2026-12-26 01:00', '2026-12-25 10:00', ['AKL', 'HNL']);
  expect(layOut(data([william, mary], [west, back])).flatMap(({ entries }) => entries.map(({ is }) => is))).toEqual(['plan', 'plan']);
});

test('a day without a time is a whole day', () => {
  const until = lane('William', { until: { at: null, on: '2026-12-24' } });
  expect(layOut(data([until, mary], [dinner]))[0]!.entries[0]!.here).toEqual([true, true]);
  const gone = lane('William', { until: { at: '2026-12-24T12:00:00Z', on: '2026-12-24' } });
  expect(layOut(data([gone, mary], [dinner]))[0]!.entries[0]!.here).toEqual([false, true]);
});

test('a driver goes between the people they pick up', () => {
  expect(bestOrder(['w', 'k', 'm'], [['w', 'm'], ['k', 'm'], ['w', 'k', 'm']])).toEqual(['w', 'm', 'k']);
  expect(bestOrder(['w', 'k', 'm'], [['w', 'k']])).toEqual(['w', 'k', 'm']);
});

test('the page names the columns, and again on the day they change', () => {
  const home = item('William home', 'w', '2026-12-27 17:00', '2026-12-27 23:00', ['EWR', 'SFO'], { confirmation: 'ABC123', price_cents: 41200, currency: 'USD' });
  const { container } = render(<Itinerary base='/trips/t1' data={data([{ ...william, detail: 'Dec 20 to 27' }, { ...mary, detail: 'Dec 20 to 30' }], [out, dinner, home])} />);
  expect([...container.querySelectorAll('.lane-head')].map((head) => head.textContent)).toEqual(['William and MaryWilliam: Dec 20 to 27Mary: Dec 20 to 30', 'William', 'Mary']);
  expect(screen.getAllByRole('link', { name: 'Mary' })[0]).toHaveAttribute('href', '/trips/t1?traveler=m');
  expect(screen.getByText('Confirmation ABC123 · 412.00 USD')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Edit Dinner' })).toHaveAttribute('data-action', 'edit-plan');
});

test('one traveler reads as a list of what they do', () => {
  const ride = item('Public transit for William from EWR', 'w', '2026-12-20 12:25', null, null, { kind: 'ride', provider: 'Public transit: AirTrain', can_edit: false });
  const { container } = render(<Itinerary base='/trips/t1' data={data(everyone, [out, ride, theirs, dinner], { only: 'w' })} />);
  expect(container.querySelector('.trip-grid')).toBeNull();
  expect(screen.getAllByRole('heading').map((day) => day.textContent)).toEqual(['Sun, Dec 20', 'Thu, Dec 24']);
  expect(within(screen.getAllByRole('listitem')[1]!).getByText('AirTrain')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: /^Edit Public transit/ })).toBeNull();
  expect(screen.queryByText('Theirs')).toBeNull();
});

test('a landing says when and where, and a viewer sees a missing ride without a button', () => {
  const redEye = { ...item('United 649', 'w', '2026-12-25 22:35', '2026-12-26 06:59', ['SFO', 'EWR'], { start_zone: 'America/Los_Angeles', end_zone: 'America/New_York' }), starts_at: '2026-12-26T06:35:00Z', ends_at: '2026-12-26T11:59:00Z' };
  render(<Itinerary base='/trips/t1' data={data([william], [redEye], { slots: [{ plan_id: 'United 649', edge: 'end', text: 'No ride yet from EWR', open: true, who: 'William', ride: null, travelers: ['w'] }] })} />);
  expect(screen.getByText('United 649 lands at EWR').previousSibling).toHaveTextContent('6:59 AM EST');
  expect(screen.getByText('No ride yet from EWR')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: /ride/i })).toBeNull();
  expect(screen.getByText('5h 24m')).toBeInTheDocument();
});

const back = (items: Item[], of: Item, lanes = everyone) => {
  const body = wayBack(items, of, lanes, null)?.body;

  return body === undefined ? null : `${body.kind} ${body.start_place}-${body.end_place} ${body.travelers?.join('') ?? ''}`;
};

test('a way back is offered from the last flight there, to where they set out', () => {
  expect(wayBack([out], out, everyone, '2026-12-27')?.body).toMatchObject({ kind: 'flight', title: '', start_date: '2026-12-27', start_place: 'EWR', end_place: 'SFO', travelers: ['w', 'm'], confirmation: null, start_time: null, end_date: null });
  const united = item('United 1234', 'w', '2026-12-20 17:00', '2026-12-20 21:25', ['SFO', 'EWR'], { start_zone: 'America/Los_Angeles', end_zone: 'America/New_York', provider: 'United', confirmation: 'ABC123', price_cents: 100 });
  // The trip ends the day they land, so nobody has said when they go back.
  expect(wayBack([united], united, everyone, '2026-12-20')?.body).toMatchObject({ title: 'United ', start_date: '', start_zone: 'America/New_York', end_zone: 'America/Los_Angeles', provider: 'United', confirmation: null, price_cents: null });

  const first = item('One', 'w', '2026-12-20 06:00', '2026-12-20 10:00', ['SFO', 'ORD']);
  const second = item('Two', 'w', '2026-12-20 12:00', '2026-12-20 14:00', ['ORD', 'EWR']);
  expect([back([first, second], first), back([first, second], second)]).toEqual([null, 'flight EWR-SFO w']);
  const train = item('Train 9', 'w', '2026-12-20 16:00', '2026-12-20 19:00', ['Newark', 'Boston'], { kind: 'train' });
  expect([back([first, second, train], second), back([first, second, train], train)]).toEqual([null, 'train Boston-Newark w']);
});

test('the way back is from where they drove on to, and a drive has one too', () => {
  const [fly, on, jacks] = [roadTrip[4]!, roadTrip[7]!, roadTrip[6]!];
  const there = roadTrip.slice(0, 6);
  expect(wayBack(there, fly, everyone, '2026-12-28')).toMatchObject({ droveTo: null, body: { start_date: '2026-12-28', start_place: 'ASE', end_place: 'SFO' } });
  // The last day is the one they drive on, so nobody has said when they go back.
  expect(wayBack(roadTrip, fly, everyone, '2026-12-26')).toMatchObject({ droveTo: 'Salt Lake City', body: { start_date: '', start_place: 'ASE', end_place: 'SFO', travelers: ['w'] } });
  expect(wayBack(roadTrip, roadTrip[0]!, everyone, '2026-12-28')).toMatchObject({ droveTo: 'Salt Lake City', body: { end_place: 'EWR', travelers: ['m'] } });
  // A day out by car changes nothing.
  const day = [drive('w', '2026-12-24 09:00', '2026-12-24 10:00', ['Aspen', 'Snowmass']), drive('w', '2026-12-24 16:00', '2026-12-24 17:00', ['Snowmass', 'Aspen'])];
  expect(wayBack([...there, ...day], fly, everyone, null)?.droveTo).toBeNull();

  const straight = drive('kj', '2026-12-22 09:00', '2026-12-22 13:00', ['Denver', 'Aspen']);
  expect(back([straight], straight)).toBe('drive Aspen-Denver kj');
  expect(back([straight, jacks], straight)).toBe('drive Aspen-Denver k');
  const named = { ...straight, plan: { ...straight.plan, title: 'Drive on I 70' } };
  expect(wayBack([named], named, everyone, null)?.body.title).toBe('');
  expect([back(roadTrip, on), alsoOn(roadTrip, on, 'j', '')]).toEqual([null, null]);
});

test('no way back is offered to someone who has one, on the way home, or to a viewer', () => {
  const home = item('Home', 'w', '2026-12-27 09:00', '2026-12-27 12:00', ['EWR', 'OAK']);
  // William goes home, to another airport nearby. Mary still has no flight.
  expect([back([out, home], out), back([out, home], home)]).toEqual(['flight EWR-SFO m', null]);
  expect(back([out, dinner], dinner)).toBeNull();
  // Their only flight is the one home, which the server can tell by the trip's dates.
  const leaving = item('Leaving', 'wm', '2026-12-27 09:00', '2026-12-27 12:00', ['EWR', 'SFO']);
  expect([back([leaving], leaving, [{ ...william, homeward: true }, { ...mary, homeward: true }]), back([leaving], leaving, [{ ...william, homeward: true }, mary])]).toEqual([null, 'flight SFO-EWR m']);
  const seen = item('Seen', 'w', '2026-12-20 09:00', '2026-12-20 12:00', ['SFO', 'EWR'], { can_edit: false });
  expect(back([seen], seen)).toBeNull();
  const all = item('All', '', '2026-12-20 09:00', '2026-12-20 12:00', ['SFO', 'EWR']);
  expect(back([all], all)).toBe('flight EWR-SFO ');
});

test('someone who is not on a flight can add their own booking of it', () => {
  const united = item('United 1', 'k', '2026-12-20 09:00', '2026-12-20 12:00', ['SFO', 'EWR'], { confirmation: 'KATH99', price_cents: 100, notes: 'Seat 4A' });
  expect(alsoOn([united], united, 'w', 'Katherine')).toMatchObject({ confirm: true, description: "Copied from Katherine's booking. Add your own confirmation number.", body: { title: 'United 1', start_time: '09:00', end_place: 'EWR', travelers: ['w'], confirmation: null, price_cents: null, notes: null } });
  const own = item('UA 1', 'w', '2026-12-20 09:00', '2026-12-20 12:00', ['SFO', 'EWR']);
  expect([alsoOn([united, own], united, 'w', ''), alsoOn([united], united, 'k', ''), alsoOn([united], united, null, ''), alsoOn([dinner], dinner, 'w', '')]).toEqual([null, null, null, null]);
});

test('a drive has both ends, and a car says who may rent it', () => {
  const straight = drive('kj', '2026-12-22 22:00', '2026-12-23 02:00', ['Denver', 'Aspen']);
  const car = (id: string, names: string[]) => item(id, 'kj', '2026-12-23 09:00', null, null, { kind: 'car', renter_names: names });
  render(<Itinerary base='/trips/t1' data={data([katherine, jack], [straight, car('SUV', ['Katherine', 'Jack']), car('Van', ['Jack'])])} />);
  expect(screen.getByText('4h')).toBeInTheDocument();
  expect(screen.getByText('Drive to Aspen (kj) arrives')).toBeInTheDocument();
  expect(screen.getByText('Rented by Katherine or Jack, not decided yet')).toBeInTheDocument();
  expect(screen.getByText('Rented by Jack')).toBeInTheDocument();
});

test('finished plans fold away automatically, including their ride prompts, without losing a red-eye in progress', () => {
  jest.useFakeTimers({ now: Date.parse('2026-12-26T06:58Z') });
  try {
    const night = item('Overnight', 'w', '2026-12-25 22:00', '2026-12-26 06:59', ['SFO', 'EWR']);
    const slot: RideSlot = { plan_id: night.plan.id, edge: 'end', text: 'Meet at arrivals', open: true, who: 'William', ride: null, travelers: ['w'] };
    render(<Itinerary base='/trips/t1' data={data([william], [night, dinner], { slots: [slot] })} />);
    expect(screen.queryByText('Dinner')).toBeNull();
    expect(screen.getByText('Overnight')).toBeInTheDocument();
    expect(screen.getByText('Overnight lands at EWR')).toBeInTheDocument();
    act(() => jest.advanceTimersByTime(60_000));
    expect(screen.queryByText('Overnight')).toBeNull();
    expect(screen.queryByText('Meet at arrivals')).toBeNull();
    expect(screen.getByText(/No plans match/)).toBeInTheDocument();
    const past = screen.getByRole('checkbox', { name: /Show past plans/ });
    fireEvent.click(past);
    expect(screen.getByText('Dinner')).toBeInTheDocument();
    expect(screen.getByText('Meet at arrivals')).toBeInTheDocument();
    fireEvent.click(past);
    expect(screen.queryByText('Dinner')).toBeNull();
  } finally {
    jest.useRealTimers();
  }
});

test('an untimed stay lasts through the last local day, even when that day is short', () => {
  const stay = item('Stay', '', '2026-03-06', '2026-03-08', null, { kind: 'lodging', end_zone: 'America/Los_Angeles' });
  const now = jest.spyOn(Date, 'now').mockReturnValue(Date.parse('2026-03-09T06:59Z'));
  render(<Itinerary base='/trips/t1' data={data([], [stay])} />);
  expect(screen.getByText('Stay')).toBeInTheDocument();
  now.mockReturnValue(Date.parse('2026-03-09T07:00Z'));
  fireEvent(document, new Event('visibilitychange'));
  expect(screen.queryByText('Stay')).toBeNull();
});

test('hiding travelers keeps shared plans, how the others got together and the original people in the edit form', () => {
  const lunch = item('Lunch', 'mk', '2026-12-24 12:00');
  const solo = item('Solo', 'k', '2026-12-24 11:00');
  const { container } = render(<Itinerary base='/trips/t1' data={data([william, mary, katherine], [out, lunch, dinner, solo])} />);
  fireEvent.click(screen.getByRole('checkbox', { name: 'Show Katherine' }));
  expect(screen.queryByText('Solo')).toBeNull();
  expect(container.querySelector('.lane-head')).toHaveTextContent('William and Mary');
  expect(JSON.parse(screen.getByRole('button', { name: 'Edit Lunch' }).getAttribute('data-plan') ?? '{}').travelers).toEqual(['m', 'k']);
  fireEvent.click(screen.getByRole('checkbox', { name: 'Show Mary' }));
  expect(screen.queryByText('Lunch')).toBeNull();
  expect(screen.getByText('Dinner')).toBeInTheDocument();
  expect(container.querySelector('.trip-grid')).toBeNull();
  fireEvent.click(screen.getByRole('checkbox', { name: 'Show Katherine' }));
  expect(screen.getByText('Solo')).toBeInTheDocument();
});

test('my stay uses the signed-in traveler rather than the one whose link is open, and includes both boundary flights', () => {
  const me = lane('William', { from: { on: '2026-12-20', at: out.ends_at }, until: { on: '2026-12-24', at: '2026-12-24T16:00:00Z' } });
  const leave = item('Home', 'wm', '2026-12-24 16:00', '2026-12-24 19:00', ['EWR', 'SFO']);
  const stay = item('Ongoing', '', '2026-12-19', '2026-12-21');
  const early = item('Breakfast', '', '2026-12-20 09:00');
  const trip = data([me, mary], [out, early, stay, leave, dinner], { only: 'm' });
  const { rerender } = render(<Itinerary base='/trips/t1' data={trip} me='w' />);
  fireEvent.click(screen.getByRole('checkbox', { name: /Only while I’m there/ }));
  expect(screen.queryByText('Dinner')).toBeNull();
  expect(screen.queryByText('Breakfast')).toBeNull();
  for (const title of ['Ongoing', 'Out', 'Home']) expect(screen.getByText(title)).toBeInTheDocument();
  rerender(<Itinerary base='/shared/example' data={trip} />);
  expect(screen.queryByRole('checkbox', { name: /Only while/ })).toBeNull();
  expect(screen.getByText('Dinner')).toBeInTheDocument();
});

test('a traveler link keeps a shared pickup tied to another booking but offers no dead reset for an empty schedule', () => {
  const slot: RideSlot = { plan_id: out.plan.id, edge: 'end', text: 'Pickup', open: true, who: 'Jack and Mary', ride: null, travelers: ['j', 'm'] };
  const trip = data(everyone, [out], { only: 'j', slots: [slot] });
  const { rerender } = render(<Itinerary base='/trips/t1' data={trip} />);
  expect(screen.getByText('Pickup')).toBeInTheDocument();
  expect(screen.queryByText('Out')).toBeNull();
  rerender(<Itinerary base='/trips/t1' data={{ ...trip, slots: [] }} />);
  expect(screen.getByText('No plans for this traveler yet.')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Show all plans' })).toBeNull();
});

test('when the personal dates and traveler selection leave nothing to see, one click restores all plans', () => {
  const me = lane('William', { from: { on: '2026-12-22', at: null }, until: { on: '2026-12-24', at: null } });
  const mine = item('Day off', 'w', '2026-12-22');
  const late = item('Later', 'm', '2026-12-25');
  render(<Itinerary base='/trips/t1' data={data([me, mary], [out, mine, late])} me='w' />);
  fireEvent.click(screen.getByRole('checkbox', { name: /Only while/ }));
  expect(screen.getByText('Day off')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('checkbox', { name: 'Show William' }));
  fireEvent.click(screen.getByRole('button', { name: 'Show all plans' }));
  for (const title of ['Out', 'Day off', 'Later']) expect(screen.getByText(title)).toBeInTheDocument();
});

test('hiding one traveler does not relabel a booking for two people as a booking for everyone', () => {
  const lunch = item('Lunch', 'wm', '2026-12-24 12:00');
  render(<Itinerary base='/trips/t1' data={data([william, mary, katherine], [lunch, dinner])} />);
  fireEvent.click(screen.getByRole('checkbox', { name: 'Show Katherine' }));
  expect(screen.getByText('Lunch').closest('.plan-card')).toHaveTextContent('William and Mary');
  expect(screen.getByText('Dinner').closest('.plan-card')).toHaveTextContent('Everyone');
});
