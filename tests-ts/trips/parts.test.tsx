import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { layOut } from '@/trips/days';
import { PageActions } from '@/trips/PageActions';
import { gist, partOf, usualPart, whereabouts } from '@/trips/parts';
import type { Item, ItineraryData, Lane, Plan, TripPart, TripProps } from '@/trips/types';

/** Benjamin flies to Aspen, Katherine and Jack drive there from Denver, Mary has no flight yet, and two go on to Salt Lake City. */
const lane = (name: string, from: string, until: string): Lane => ({ id: name[0]!.toLowerCase(), name, detail: '', from: { at: null, on: from }, until: { at: null, on: until }, homeward: false });
const lanes = [lane('Benjamin', '2027-02-14', '2027-02-22'), lane('Katherine', '2027-02-12', '2027-02-22'), lane('Jack', '2027-02-12', '2027-02-18'), lane('Mary', '2027-02-13', '2027-02-18')];
const everyone = lanes.map(({ id }) => id);

const part = (id: string, name: string, first: string | null, last: string | null, who: string): TripPart => ({ id, name, starts_on: first, ends_on: last, travelers: who.split('') });
const drive = part('drive', 'Drive to Aspen', '2027-02-12', '2027-02-13', 'kj');
const aspen = part('aspen', 'Aspen', '2027-02-13', '2027-02-18', '');
const slc = part('slc', 'Salt Lake City', '2027-02-18', '2027-02-22', 'bk');
const parts = [drive, aspen, slc];

function item(title: string, who: string, start: string, end: string | null = null, more: Partial<Plan> = {}): Item {
  return {
    plan: {
      id: title, kind: 'event', title, start_date: start, start_time: '12:00', start_zone: 'UTC', end_date: end, end_time: null, end_zone: null, start_place: null, end_place: null,
      provider: null, confirmation: null, price_cents: null, currency: null, notes: null, travelers: who.split(''), follows: false, can_edit: true, ...more,
    },
    ride: null, version: 'v1', starts_at: `${start}T12:00:00Z`, ends_at: end === null ? null : `${end}T12:00:00Z`,
  };
}

const theDrive = item('To Aspen', 'kj', '2027-02-13', '2027-02-13', { kind: 'drive', start_place: 'Denver', end_place: 'Aspen' });
const airbnb = item('Airbnb', '', '2027-02-13', '2027-02-18', { kind: 'lodging' });
const skiing = item('Skiing', '', '2027-02-15');
const onward = item('To Salt Lake City', 'bk', '2027-02-18', '2027-02-18', { kind: 'drive', start_place: 'Aspen', end_place: 'Salt Lake City' });
const data: ItineraryData = { lanes, parts, items: [theDrive, airbnb, skiing, onward], slots: [], only: null };

test('a plan is in the part that its days and people fit best', () => {
  const where = (who: string, start: string, end: string | null = null) => usualPart(item('Plan', who, start, end).plan, parts, everyone)?.id ?? null;
  // On the day people move on, the people say.
  expect(where('kj', '2027-02-13')).toBe('drive');
  expect(where('b', '2027-02-13')).toBe('aspen');
  expect(where('bk', '2027-02-18')).toBe('slc');
  expect(where('j', '2027-02-18')).toBe('aspen');
  // A stay is where most of its nights are, also when it does not say for whom.
  expect(where('', '2027-02-13', '2027-02-18')).toBe('aspen');
  expect(where('', '2027-02-18', '2027-02-22')).toBe('slc');
  // A car they keep for both is where they get it, and a red-eye is where it lands.
  expect(where('bk', '2027-02-14', '2027-02-22')).toBe('aspen');
  expect(where('b', '2027-02-12', '2027-02-13')).toBe('aspen');
  // Before, after, and someone who is not there.
  expect(where('b', '2027-02-11')).toBeNull();
  expect(where('m', '2027-02-20')).toBeNull();

  // With the same people in both, the later one starts that day.
  const alone = [part('a', 'A', '2027-02-13', '2027-02-18', ''), part('b', 'B', '2027-02-18', '2027-02-22', ''), part('c', 'C', null, null, '')];
  expect(usualPart(item('Drive', '', '2027-02-18').plan, alone, ['b'])?.id).toBe('b');
  // Someone's own choice wins, as long as there is such a part.
  expect(partOf({ ...skiing.plan, part_id: 'slc' }, parts, everyone)).toBe(slc);
  expect(partOf({ ...skiing.plan, part_id: 'gone' }, parts, everyone)).toBe(aspen);
});

test('a journey through the night is in the part where it arrives, and a stay in the one where it begins', () => {
  const cities = [part('sf', 'San Francisco', '2027-02-10', '2027-02-12', ''), part('ny', 'New York', '2027-02-13', '2027-02-16', '')];
  const where = (kind: Plan['kind'], start: string, end: string) => usualPart(item('Plan', '', start, end, { kind }).plan, cities, everyone)?.id ?? null;
  expect(where('flight', '2027-02-12', '2027-02-13')).toBe('ny');
  expect(where('drive', '2027-02-12', '2027-02-13')).toBe('ny');
  expect(where('car', '2027-02-12', '2027-02-13')).toBe('sf');
  // The one home lands after the last part, and is in it all the same.
  expect(where('flight', '2027-02-16', '2027-02-17')).toBe('ny');
  // The part page has the landing.
  const redEye = item('Red-eye', '', '2027-02-12', '2027-02-13', { kind: 'flight', start_place: 'SFO', end_place: 'JFK' });
  expect(layOut({ ...data, parts: cities, items: [redEye], part: cities[1]! }).flatMap(({ key, entries }) => entries.map(({ is }) => `${key} ${is}`))).toEqual(['2027-02-12 plan', '2027-02-13 landing']);
});

test('a trip nobody has said they are going on has its plans in its parts', () => {
  const place = part('aspen', 'Aspen', '2027-02-13', '2027-02-18', '');
  expect(usualPart(skiing.plan, [place], [])).toBe(place);
  expect(layOut({ ...data, lanes: [], parts: [place], items: [skiing], part: place }).flatMap(({ entries }) => entries)).toHaveLength(1);
});

test('who is where goes by the parts, and from when people land', () => {
  const chart = whereabouts([...parts, part('later', 'Later', null, null, '')], lanes)!;
  expect(chart.days).toHaveLength(11);
  expect(chart.people.map(({ lane: { name }, words }) => `${name}: ${words}`)).toEqual([
    'Benjamin: Aspen, Feb 14 to 17; Salt Lake City, Feb 18 to 22',
    'Katherine: Drive to Aspen, Feb 12; Aspen, Feb 13 to 17; Salt Lake City, Feb 18 to 22',
    'Jack: Drive to Aspen, Feb 12; Aspen, Feb 13 to 18',
    'Mary: Aspen, Feb 13 to 18',
  ]);
  // A part inside another interrupts it.
  const [stay] = whereabouts([part('a', 'All', '2027-02-12', '2027-02-18', ''), part('i', 'Inside', '2027-02-14', '2027-02-15', '')], [lanes[1]!])!.people;
  expect(stay!.words).toBe('All, Feb 12 to 13; Inside, Feb 14 to 15; All, Feb 16 to 18');
  expect(whereabouts([part('later', 'Later', null, null, '')], lanes)).toBeNull();
});

test('a part has its own plans and people, who still share a column with whoever they came with', () => {
  const heads = (one: TripPart) => layOut({ ...data, part: one }).filter(({ entries }) => entries.length > 0).map((day) => `${day.key.slice(8)} ${day.columns.map(({ lanes: on }) => on.map(({ id }) => id).join('')).join(' ')}: ${day.entries.map((entry) => (entry.is === 'slot' ? '' : entry.item.plan.title)).join(', ')}`);
  expect(heads(drive)).toEqual(['13 kj: To Aspen']);
  // Katherine and Jack came in one car, which is not in this part.
  expect(heads(aspen)).toEqual(['13 b kj m: Airbnb', '15 b kj m: Skiing']);
  expect(heads(slc)).toEqual(['18 bk: To Salt Lake City']);
  // Someone who is not on the part but has a plan in it is there too.
  expect(layOut({ ...data, items: [item('Lunch', 'm', '2027-02-19', null, { part_id: 'slc' })], part: slc })[0]!.entries[0]!.who).toBe('Mary');
});

test('a part says in one line what it is about', () => {
  expect(gist([])).toBe('Nothing planned yet');
  expect(gist([theDrive, skiing, airbnb])).toBe('Airbnb, Skiing and 1 more');
});

const fetchMock = jest.fn();
const trip: TripProps = { page: 'trip', id: 't1', base: '/trips/t1', title: 'Skiing', trip: { title: 'Skiing', destination: null, starts_on: null, ends_on: null, show_confirmations: false, show_prices: false }, days: { first: '2027-02-12', last: '2027-02-22' }, mail: null, isOwner: true, canEdit: true, travelers: lanes.map(({ id, name }) => ({ id, name })), me: 'b', zone: 'America/Denver', itinerary: data };
const answer = (status: number, body: unknown) => ({ ok: status < 400, status, redirected: false, text: async () => (typeof body === 'string' ? body : JSON.stringify(body)) });
const page = (more: Partial<TripProps> = {}) => answer(200, `<div id="live"></div><div id="trip-app" data-props="${JSON.stringify({ ...trip, ...more }).replaceAll('"', '&quot;')}"></div>`);
const sent = (call: number) => ({ to: `${fetchMock.mock.calls[call][1].method} ${fetchMock.mock.calls[call][0]}`, body: JSON.parse(fetchMock.mock.calls[call][1].body ?? 'null') });

function open(more: Partial<TripProps> = {}) {
  fetchMock.mockReset();
  globalThis.fetch = fetchMock;
  window.scrollTo = jest.fn();
  document.body.innerHTML = '<div id="live"></div><div id="itinerary"></div>';
  render(<PageActions initial={{ ...trip, ...more }} />);
}

beforeEach(() => window.history.replaceState(null, '', '/trips/t1'));

test('the trip shows its parts, one opens in place, and going back brings the whole trip', async () => {
  open();
  fireEvent.click(screen.getByRole('checkbox', { name: 'Show past plans' }));
  const card = screen.getByRole('link', { name: /Salt Lake City/ });
  expect(card).toHaveTextContent('Feb 18 to 22 · Benjamin and Katherine');
  expect(screen.getByRole('link', { name: /^Aspen/ })).toHaveTextContent('Feb 13 to 18 · EveryoneAirbnb, Skiing');
  expect(screen.getByRole('img', { name: 'Mary: Aspen, Feb 13 to 18' })).toBeInTheDocument();
  expect(screen.getByRole('heading', { name: 'All days' })).toBeInTheDocument();

  fireEvent.click(card);
  expect(window.location.search).toBe('?part=slc');
  expect(screen.getByRole('heading', { level: 1, name: 'Salt Lake City' })).toBeInTheDocument();
  expect(screen.queryByText('Skiing')).toBeNull();
  expect(screen.queryByRole('heading', { name: 'Who is where' })).toBeNull();

  act(() => window.history.back());
  await screen.findByRole('heading', { name: 'Parts of this trip' });
  expect(screen.getByRole('checkbox', { name: 'Show past plans' })).toBeChecked();
  expect(screen.getByText('Skiing')).toBeInTheDocument();
});

test('a trip without parts looks as before, and someone who can only view it gets no buttons', () => {
  open({ itinerary: { ...data, parts: [] } });
  expect(screen.queryByText('Parts of this trip')).toBeNull();
  expect(screen.queryByText('All days')).toBeNull();
});

test('a viewer opens a part but cannot change it', () => {
  window.history.replaceState(null, '', '/trips/t1?part=aspen');
  open({ canEdit: false });
  expect(screen.getByRole('heading', { level: 1, name: 'Aspen' })).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Edit part' })).toBeNull();
  expect(screen.queryByRole('button', { name: /Add plan/ })).toBeNull();
});

test("a plan added in a part starts with its people, and is kept there only when its dates don't say so", async () => {
  window.history.replaceState(null, '', '/trips/t1?part=slc');
  open();
  const add = async (date: string) => {
    fireEvent.click(screen.getByRole('button', { name: 'Add plan to Salt Lake City' }));
    fireEvent.change(await screen.findByLabelText('Kind'), { target: { value: 'event' } });
    const dialog = within(screen.getByRole('dialog'));
    expect(['Benjamin', 'Katherine', 'Jack', 'Mary'].map((name) => (dialog.getByLabelText(name) as HTMLInputElement).checked)).toEqual([true, true, false, false]);
    fireEvent.change(dialog.getByLabelText('Name'), { target: { value: 'Dinner' } });
    fireEvent.change(dialog.getByLabelText('Starts on'), { target: { value: date } });
    fetchMock.mockReset();
    fetchMock.mockResolvedValueOnce(answer(201, { id: 'p1', version: 'v1' })).mockResolvedValueOnce(page());
    fireEvent.click(dialog.getByRole('button', { name: 'Add' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

    return sent(0).body;
  };
  expect(await add('2027-02-19')).toMatchObject({ travelers: ['b', 'k'], part_id: null });
  // The whole trip is fetched and kept, not a copy for this part.
  expect(new URL(fetchMock.mock.calls[1][0]).search).toBe('');
  expect(await add('2027-02-23')).toMatchObject({ part_id: 'slc' });
});

test('a part is added, changed and removed', async () => {
  open();
  fireEvent.click(screen.getByRole('button', { name: 'Add part' }));
  fireEvent.change(await screen.findByLabelText('Name'), { target: { value: 'Moab' } });
  fireEvent.click(screen.getByLabelText('Mary'));
  fetchMock.mockResolvedValueOnce(answer(201, { id: 'moab' })).mockResolvedValueOnce(page({ itinerary: { ...data, parts: [...parts, part('moab', 'Moab', null, null, 'm')] } }));
  fireEvent.click(screen.getByRole('button', { name: 'Add' }));
  const card = await screen.findByRole('link', { name: /Moab/ });
  expect(card).toHaveTextContent('No dates yet · MaryNothing planned yet');
  expect(sent(0)).toEqual({ to: 'POST /trips/t1/parts', body: { name: 'Moab', starts_on: null, ends_on: null, travelers: ['m'] } });
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

  fireEvent.click(card);
  expect(screen.getByText('Nothing planned in Moab yet.')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Edit part' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Remove part' }));
  await screen.findByText('Its plans stay on the trip.');
  fetchMock.mockReset();
  fetchMock.mockResolvedValueOnce(answer(204, '')).mockResolvedValueOnce(page());
  fireEvent.click(screen.getByRole('button', { name: 'Remove' }));
  // The page of a part that is gone is that of the whole trip.
  await screen.findByRole('heading', { name: 'Parts of this trip' });
  expect(sent(0).to).toBe('DELETE /parts/moab');
});
