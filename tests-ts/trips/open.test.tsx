import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { combine, tidy } from '@/trips/offline/changes';
import { preview } from '@/trips/offline/preview';
import { type Change, dropEverything, open as openQueue, queue, waiting } from '@/trips/offline/waiting';
import { listed, questions, stillOpen } from '@/trips/open';
import { PageActions } from '@/trips/PageActions';
import type { Item, ItineraryData, Lane, OpenItem, Plan, TripPart, TripProps } from '@/trips/types';

/** Benjamin flies to Aspen. Mary comes too, but nobody knows how, and Katherine or Benjamin rents the car. */
const lanes: Lane[] = ['Benjamin', 'Katherine', 'Mary'].map((name) => ({ id: name[0]!.toLowerCase(), name, detail: '', from: { at: null, on: null }, until: { at: null, on: null }, homeward: false }));
const everyone = lanes.map(({ id }) => id);
const aspen: TripPart = { id: 'aspen', name: 'Aspen', starts_on: '2027-02-13', ends_on: '2027-02-18', travelers: [] };
const slc: TripPart = { id: 'slc', name: 'Salt Lake City', starts_on: '2027-02-18', ends_on: '2027-02-22', travelers: ['b', 'k'] };
const parts = [aspen, slc];
const openItem = (id: string, title: string, more: Partial<OpenItem> = {}): OpenItem => ({ id, title, kind: null, notes: null, part_id: null, travelers: [], ...more });
const airbnb = openItem('o1', 'Airbnb in Salt Lake City', { kind: 'lodging', part_id: 'slc', notes: 'Near the slopes' });
const way = openItem('o2', "Mary's way there", { kind: 'flight', part_id: 'aspen', travelers: ['m'] });
const insurance = openItem('o3', 'Ski passes');

function item(title: string, who: string, start: string, more: Partial<Item['plan']> = {}): Item {
  const plan: Item['plan'] = {
    id: title, kind: 'event', title, start_date: start, start_time: '12:00', start_zone: 'UTC', end_date: null, end_time: null, end_zone: null, start_place: null, end_place: null,
    provider: null, confirmation: null, price_cents: null, currency: null, notes: null, travelers: who.split(''), follows: false, when: '', route: null, price: null, can_edit: true, ...more,
  };

  return { plan, leg: null, flight: null, status: null, ride: null, version: 'v1', starts_at: `${start}T12:00:00Z`, ends_at: null };
}

const flight = item('United 1', 'b', '2027-02-13', { kind: 'flight' });
const car = item('SUV', 'bk', '2027-02-18', { kind: 'car', renters: ['b', 'k'], renter_names: ['Benjamin', 'Katherine'] });
const data: ItineraryData = { lanes, parts, items: [flight, car], open_items: [airbnb, way, insurance], slots: [], only: null };
const titles = (more: Partial<ItineraryData>) => listed({ ...data, ...more }).map(({ title }) => title);

test('each page lists what is open there', () => {
  expect(titles({})).toEqual(['Ski passes']);
  expect(titles({ part: aspen })).toEqual(["Mary's way there"]);
  expect(titles({ part: slc })).toEqual(['Airbnb in Salt Lake City', 'Benjamin or Katherine rents the car']);
  // What is for a part's people is not for Mary.
  expect(titles({ only: 'm' })).toEqual(["Mary's way there", 'Ski passes']);
  expect(titles({ parts: [] })).toHaveLength(4);
  // A trip kept on this device from before there were any, with one renter.
  expect(questions({ lanes, items: [item('SUV', '', '2027-02-18', { kind: 'car', renter_names: ['Benjamin'] })], slots: [], only: null })).toEqual([]);
});

test('a plan settles it for its people, and it stays open for the others', () => {
  const left = (settled: string, on: string) => stillOpen([airbnb, insurance], settled, on.split(''), parts, everyone).map(({ id, travelers }) => `${id} ${travelers.join('')}`);
  expect(left('o1', 'b')).toEqual(['o1 k', 'o3 ']);
  expect(left('o1', 'bkm')).toEqual(['o3 ']);
  expect(left('o1', '')).toEqual(['o3 ']);
  expect(left('o3', 'b')).toEqual(['o1 ', 'o3 km']);
  expect(left('gone', 'b')).toEqual(['o1 ', 'o3 ']);
});

test('without a connection it is settled too, also when the waiting plan changes', () => {
  openQueue('1');
  dropEverything();
  const body = { ...tidy(item('Cabin', 'bk', '2027-02-18').plan), decides: 'o1' };
  const change = (what: Change['what']): Change => ({ id: 'p1', trip: 't1', tripTitle: '', names: {}, at: '', rev: 0, tried: false, problem: null, what });
  queue(change({ is: 'add', body: tidy(body), sent: null }));
  expect(preview(data, 't1', waiting.get()).open_items!.map(({ id }) => id)).toEqual(['o2', 'o3']);
  const edited = tidy({ ...item('Cabin', 'b', '2027-02-18').plan, title: 'Lodge' });
  queue(change({ is: 'edit', before: tidy(body), body: edited, version: null, sent: null }));
  expect(waiting.get()[0]!.what).toMatchObject({ is: 'add', body: { title: 'Lodge', decides: 'o1' } });
  expect(preview(data, 't1', waiting.get()).open_items!.map(({ id, travelers }) => `${id} ${travelers.join('')}`)).toEqual(['o1 k', 'o2 m', 'o3 ']);
  // It is no change to a plan.
  expect(combine(tidy(body), tidy(body), edited).clashes).toEqual([]);
  dropEverything();
});

const fetchMock = jest.fn();
const trip: TripProps = { page: 'trip', id: 't1', base: '/trips/t1', title: 'Skiing', trip: { title: 'Skiing', destination: null, starts_on: null, ends_on: null, show_confirmations: false, show_prices: false }, days: { first: '2027-02-13', last: '2027-02-22' }, mail: null, isOwner: true, canEdit: true, travelers: lanes.map(({ id, name }) => ({ id, name })), me: 'b', zone: 'America/Denver', itinerary: data };
const answer = (status: number, body: unknown) => ({ ok: status < 400, status, redirected: false, text: async () => (typeof body === 'string' ? body : JSON.stringify(body)) });
const page = () => answer(200, `<div id="live"></div><div id="trip-app" data-props="${JSON.stringify(trip).replaceAll('"', '&quot;')}"></div>`);
const sent = () => ({ to: `${fetchMock.mock.calls[0][1].method} ${fetchMock.mock.calls[0][0]}`, body: JSON.parse(fetchMock.mock.calls[0][1].body ?? 'null') as Partial<Plan> });

function show(more: Partial<TripProps> = {}, search = '') {
  fetchMock.mockReset();
  globalThis.fetch = fetchMock;
  window.scrollTo = jest.fn();
  window.history.replaceState(null, '', `/trips/t1${search}`);
  document.body.innerHTML = '<div id="live"></div><div id="itinerary"></div><button data-action="add-plan" data-date="2027-02-13">Add plan</button>';
  render(<PageActions initial={{ ...trip, ...more }} />);
}

async function submit(name: string) {
  fetchMock.mockResolvedValueOnce(answer(201, { id: 'x', version: 'v' })).mockResolvedValueOnce(page());
  fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name }));
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

  return sent();
}

test('the whole trip names what is open, and shows who comes without anyone knowing how', () => {
  show();
  expect(screen.getByRole('link', { name: /Salt Lake City/ })).toHaveTextContent('Not decided: Airbnb in Salt Lake CityNot decided: Benjamin or Katherine rents the car');
  expect(screen.getByRole('heading', { name: 'Not decided yet' }).parentElement).toHaveTextContent('EveryoneSki passes');
  expect(screen.getByRole('img', { name: 'Mary: Aspen, Feb 13 to 18, not decided how they get there' })).toBeInTheDocument();
  expect(screen.getByRole('img', { name: /^Benjamin: Aspen, Feb 13 to 17;/ })).toBeInTheDocument();
  expect(screen.getByText('Coming, not decided how')).toBeInTheDocument();
});

test('someone who can only view the trip sees what is open without buttons', () => {
  show({ canEdit: false }, '?part=slc');
  expect(screen.getByText('Airbnb in Salt Lake City')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: /Decide|^Edit:|Choose/ })).toBeNull();
});

test('deciding starts a plan with what is known', async () => {
  show({}, '?part=slc');
  fireEvent.click(screen.getByRole('button', { name: 'Decide: Airbnb in Salt Lake City' }));
  const dialog = within(await screen.findByRole('dialog'));
  expect(dialog.getByLabelText('Name')).toHaveValue('Airbnb in Salt Lake City');
  expect(dialog.getByLabelText('Check in on')).toHaveValue('2027-02-18');
  expect(dialog.queryByRole('button', { name: 'Not decided yet' })).toBeNull();
  expect(await submit('Add')).toMatchObject({ to: 'POST /trips/t1/plans', body: { kind: 'lodging', notes: 'Near the slopes', travelers: ['b', 'k'], decides: 'o1' } });
});

test('deciding how someone comes asks for the flight, for that person', async () => {
  show({}, '?part=aspen');
  fireEvent.click(screen.getByRole('button', { name: "Decide: Mary's way there" }));
  const dialog = within(await screen.findByRole('dialog'));
  expect(dialog.getByLabelText('Flight')).toHaveValue('');
  expect(['Benjamin', 'Katherine', 'Mary'].map((name) => (dialog.getByLabelText(name) as HTMLInputElement).checked)).toEqual([false, false, true]);
});

test('deciding again starts with the people a waiting plan left', async () => {
  openQueue('1');
  dropEverything();
  const body = { ...tidy(item('United 2', 'm', '2027-02-13', { kind: 'flight' }).plan), decides: 'o2' };
  queue({ id: 'p1', trip: 't1', tripTitle: '', names: {}, at: '', rev: 0, tried: false, problem: null, what: { is: 'add', body, sent: null } });
  show({ itinerary: { ...data, open_items: [{ ...way, travelers: ['b', 'm'] }] } }, '?part=aspen');
  fireEvent.click(screen.getByRole('button', { name: "Decide: Mary's way there" }));
  const dialog = within(await screen.findByRole('dialog'));
  expect(['Benjamin', 'Katherine', 'Mary'].map((name) => (dialog.getByLabelText(name) as HTMLInputElement).checked)).toEqual([true, false, false]);
  dropEverything();
});

test('what someone typed for a plan can be kept as not decided', async () => {
  show();
  fireEvent.click(screen.getByRole('button', { name: 'Add plan' }));
  fireEvent.change(await screen.findByLabelText('Kind'), { target: { value: 'lodging' } });
  fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Hotel on the way' } });
  fireEvent.click(screen.getByLabelText('Katherine'));
  fireEvent.click(screen.getByRole('button', { name: 'Not decided yet' }));
  expect(await screen.findByLabelText('What is it?')).toHaveValue('Hotel on the way');
  fireEvent.change(screen.getByLabelText('Part of the trip'), { target: { value: 'aspen' } });
  expect(await submit('Add')).toEqual({ to: 'POST /trips/t1/open-items', body: { title: 'Hotel on the way', kind: 'lodging', notes: null, part_id: 'aspen', travelers: ['k'] } });
});

test('an open item is changed and removed', async () => {
  show();
  fireEvent.click(screen.getByRole('button', { name: 'Edit: Ski passes' }));
  fireEvent.change(await screen.findByLabelText('Notes'), { target: { value: 'Cheaper online' } });
  expect(await submit('Save')).toMatchObject({ to: 'PUT /open-items/o3', body: { title: 'Ski passes', kind: null, notes: 'Cheaper online', part_id: null } });
  fetchMock.mockReset();
  fireEvent.click(screen.getByRole('button', { name: 'Edit: Ski passes' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Remove' }));
  await screen.findByText(/no longer matters/);
  expect((await submit('Remove')).to).toBe('DELETE /open-items/o3');
});
