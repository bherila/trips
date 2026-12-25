import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { Comments } from '@/trips/Comments';
import { airportCode, airportLabel, dayWords, endDate, findAirports, loadAirportNames, loadAirports, onlyAirport, tripAirports } from '@/trips/legs';
import { refreshLive } from '@/trips/live';
import { PageActions } from '@/trips/PageActions';
import { toCents } from '@/trips/PlanDialog';

const answer = (status: number, body: unknown) => ({ ok: status < 400, status, redirected: false, text: async () => (typeof body === 'string' ? body : JSON.stringify(body)) });
const fetchMock = jest.fn();
const sentBody = (call: number) => JSON.parse(fetchMock.mock.calls[call][1].body);

beforeEach(() => {
  fetchMock.mockReset();
  globalThis.fetch = fetchMock;
  document.body.innerHTML = '';
});

const trip = { title: 'Christmas', destination: null, starts_on: '2026-12-23', ends_on: '2026-12-27', show_confirmations: false, show_prices: false };
const props = { page: 'trip' as const, id: 't1', base: '/trips/t1', title: 'Christmas', trip, days: { first: '2026-12-23', last: '2026-12-27' }, mail: null, isOwner: true, canEdit: true, travelers: [{ id: 'b', name: 'Benjamin' }, { id: 'm', name: 'Mary' }], me: 'b', zone: null, itinerary: { lanes: [], items: [], slots: [], only: null } };

function openAddPlan() {
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="add-plan" data-date="2026-12-23">Add plan</button></div>');
  render(<PageActions initial={props} />);
  fireEvent.click(screen.getByText('Add plan'));
}

test('prices are read as cents, and anything else is refused', () => {
  expect(toCents('')).toBeNull();
  expect(toCents('$1,204.50')).toBe(120450);
  expect(toCents('19.99')).toBe(1999);
  expect(toCents('about 20')).toBeNaN();
});

test('adding a flight sends the plan, then swaps in the page the server rendered', async () => {
  openAddPlan();
  fireEvent.change(await screen.findByLabelText('Flight'), { target: { value: 'United 1234' } });
  fireEvent.change(screen.getByLabelText('Departs on'), { target: { value: '2026-12-24' } });
  expect(screen.queryByLabelText('Arrives on')).toBeNull();

  fetchMock.mockResolvedValueOnce(answer(201, { id: 'p1' }));
  fetchMock.mockResolvedValueOnce(answer(200, '<title>Christmas</title><div id="live">United 1234 is here</div>'));
  fireEvent.click(screen.getByRole('button', { name: 'Add' }));

  await screen.findByText('United 1234 is here');
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  expect(fetchMock.mock.calls[0][0]).toBe('/trips/t1/plans');
  expect(sentBody(0)).toMatchObject({ kind: 'flight', title: 'United 1234', start_date: '2026-12-24', end_date: '2026-12-24', end_time: null, price_cents: null, currency: null, travelers: ['b'] });
});

const type = (label: string, value: string) => fireEvent.change(screen.getByLabelText(label), { target: { value } });

async function savedBody(button: string) {
  fetchMock.mockResolvedValueOnce(answer(200, { id: 'p1' }));
  fetchMock.mockResolvedValueOnce(answer(200, '<title>Christmas</title><div id="live">Saved</div>'));
  fireEvent.click(screen.getByRole('button', { name: button }));
  await screen.findByText('Saved');

  return sentBody(0);
}

test('airports give the time zones, and the times give the day a flight lands', async () => {
  openAddPlan();
  await screen.findByLabelText('Flight');
  type('Flight', 'United 1');
  type('From', 'sfo');
  type('Departs at', '22:30');
  type('To', 'EWR');
  type('Arrives at', '06:45');
  expect(await screen.findByText('Los Angeles time')).toBeInTheDocument();
  expect(screen.getByText('New York time, next day')).toBeInTheDocument();
  expect(await savedBody('Add')).toMatchObject({ start_zone: 'America/Los_Angeles', end_zone: 'America/New_York', start_date: '2026-12-23', end_date: '2026-12-24' });
});

test('a time zone and a day someone sets are kept', async () => {
  openAddPlan();
  await screen.findByLabelText('Flight');
  type('Flight', 'United 1');
  type('To', 'EWR');
  await screen.findByText(/^New York time/);
  fireEvent.click(screen.getByRole('button', { name: 'New York time, same day. Change' }));
  expect(screen.getByLabelText('Time zone of arrival')).toHaveValue('America/New_York');
  type('Time zone of arrival', 'America/Chicago');
  type('Arrives on', '2026-12-26');
  type('Departs on', '2026-12-25');
  expect(await savedBody('Add')).toMatchObject({ end_zone: 'America/Chicago', start_date: '2026-12-25', end_date: '2026-12-26' });
});

const flight = { id: 'p1', kind: 'flight', title: 'United 1', start_date: '2026-12-23', start_time: '22:30', start_zone: 'America/Los_Angeles', end_date: '2026-12-24', end_time: '06:45', end_zone: 'America/Toronto', start_place: 'SFO', end_place: 'EWR', provider: null, confirmation: 'ABC123', price_cents: null, currency: null, notes: null, travelers: ['b'], follows: false };

function openEdit(plan: object) {
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="edit-plan">Edit</button></div>');
  document.querySelector('button')!.dataset.plan = JSON.stringify(plan);
  render(<PageActions initial={props} />);
  fireEvent.click(screen.getByText('Edit'));
}

test('a saved flight keeps its time zones, and moves whole when its date changes', async () => {
  openEdit(flight);
  expect(await screen.findByText('Toronto time, next day')).toBeInTheDocument();
  expect(screen.queryByLabelText('Confirmation number')).toBeNull();
  fireEvent.click(screen.getByRole('button', { name: 'More: Confirmation ABC123' }));
  expect(screen.getByLabelText('Confirmation number')).toHaveValue('ABC123');
  type('Departs on', '2026-12-30');
  expect(await savedBody('Save')).toMatchObject({ kind: 'flight', start_date: '2026-12-30', end_date: '2026-12-31', end_zone: 'America/Toronto', confirmation: 'ABC123' });
});

test('an event over several days shows its last day', async () => {
  openEdit({ ...flight, kind: 'event', title: 'Festival', start_time: null, end_date: '2026-12-26', end_time: null });
  expect(await screen.findByLabelText('Ends on')).toHaveValue('2026-12-26');
  expect(await savedBody('Save')).toMatchObject({ kind: 'event', end_date: '2026-12-26', end_time: null });
});

test('a new stay has no check-out until someone gives one, and its times are optional', async () => {
  openAddPlan();
  fireEvent.change(await screen.findByLabelText('Kind'), { target: { value: 'lodging' } });
  expect(screen.getByLabelText('Check out on')).toHaveValue('');
  expect(screen.queryByLabelText('Check in at')).toBeNull();
  type('Name', 'Hotel');
  type('Check out on', '2026-12-27');
  fireEvent.click(screen.getByRole('button', { name: 'Confirmation, price and more' }));
  type('Check in at', '15:00');
  expect(await savedBody('Add')).toMatchObject({ kind: 'lodging', start_date: '2026-12-23', start_time: '15:00', end_date: '2026-12-27', end_time: null });
});

test('a trip takes its dates from its plans, unless someone sets them', async () => {
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="edit-trip">Edit trip</button></div>');
  render(<PageActions initial={{ ...props, trip: { ...trip, starts_on: null, ends_on: null } }} />);
  fireEvent.click(screen.getByText('Edit trip'));
  expect(await screen.findByText('The trip runs from its first plan to its last.')).toBeInTheDocument();
  expect(screen.queryByLabelText('First day')).toBeNull();

  const byHand = screen.getByLabelText('Set the dates myself');
  fireEvent.click(byHand);
  expect(screen.getByLabelText('First day')).toHaveValue('2026-12-23');
  expect(screen.getByLabelText('Last day')).toHaveValue('2026-12-27');
  fireEvent.click(byHand);
  expect(await savedBody('Save')).toMatchObject({ title: 'Christmas', starts_on: null, ends_on: null });
});

test('the end is the first one after the start, also across the date line', () => {
  const [la, sydney, tokyo, honolulu] = ['America/Los_Angeles', 'Australia/Sydney', 'Asia/Tokyo', 'Pacific/Honolulu'];
  const ends = (start: string, from: string, end: string, to: string) => endDate('2026-12-23', { time: start, zone: from }, { time: end, zone: to });
  expect(ends('08:00', la, '16:25', 'America/New_York')).toBe('2026-12-23');
  expect(ends('22:00', la, '07:30', sydney)).toBe('2026-12-25');
  expect(ends('00:05', tokyo, '12:05', honolulu)).toBe('2026-12-22');
  expect(ends('08:00', la, '', la)).toBe('2026-12-23');
  expect(ends('08:00', 'Nowhere', '07:00', la)).toBe('2026-12-23');
  expect(dayWords('2026-12-31', '2027-01-01')).toBe('next day');
});

test('an airport is found by its code', async () => {
  expect(['ewr', 'Newark (EWR)', 'Newark', '', 'Rye (NY)'].map(airportCode)).toEqual(['EWR', 'EWR', null, null, null]);
  const airports = await loadAirports();
  expect(['EWR', 'PHX', 'LHR', 'QQQ'].map((code) => airports.get(code))).toEqual(['America/New_York', 'America/Phoenix', 'Europe/London', undefined]);
});

test('an airport is found by any part of its code, city or name', async () => {
  const airports = await loadAirportNames();
  const codes = (text: string, suggested: string[] = []) => findAirports(airports, text, suggested).map(({ code }) => code);
  expect(codes('sf')).toContain('SFO');
  expect([codes('SFO')[0], codes('San Francisco')[0], codes('san fr')[0], codes('n francisco')[0], codes('ancisc')[0], codes('SFO - San Francisco')[0]]).toEqual(Array(6).fill('SFO'));
  expect(codes('newark')[0]).toBe('EWR');
  expect(codes('são paulo')).toEqual(codes('Sao Paulo'));
  expect(codes('heathrow')).toEqual(['LHR']);
  expect(codes('london').slice(0, 4).toSorted()).toEqual(['LGW', 'LHR', 'LTN', 'STN']);
  expect(codes('london', ['LCY'])[0]).toBe('LCY');
  expect([codes('qqqq'), codes(''), codes(' - ')]).toEqual([[], [], []]);
  expect(codes('San').length).toBe(20);
  expect(airportLabel(airports.find(({ code }) => code === 'SFO')!)).toBe('SFO - San Francisco');
  expect(['ewr', 'Newark', 'heathrow', 'London', 'Lond', ''].map((text) => onlyAirport(airports, text)?.code ?? null)).toEqual(['EWR', 'EWR', 'LHR', null, null, null]);
  // Both lists have the same airports.
  expect(airports.map(({ code }) => code).toSorted()).toEqual([...(await loadAirports()).keys()].toSorted());
});

test('the airports of a trip are suggested where they are used most', () => {
  const flights = [['SFO', 'EWR'], ['EWR', 'SFO'], ['DEN', 'EWR'], ['Somewhere', null]].map(([start_place = null, end_place = null]) => ({ start_place, end_place }));
  expect(tripAirports(flights, 'end')).toEqual(['EWR', 'SFO', 'DEN']);
  expect(tripAirports(flights.slice(1), 'start')).toEqual(['EWR', 'DEN', 'SFO']);
});

const airportOptions = () => screen.queryAllByRole('option').filter((option) => option.dataset.slot === 'autocomplete-item');
const options = () => airportOptions().map((option) => option.firstChild?.textContent);

test('a flight finds its airport, and so its time zone, as someone types', async () => {
  openAddPlan();
  await screen.findByLabelText('Flight');
  type('Flight', 'United 1');
  // A browser says how text got there, and the list only opens for typing.
  fireEvent.input(screen.getByLabelText('From'), { target: { value: 'san franc' }, inputType: 'insertText' });
  await waitFor(() => expect(options()[0]).toBe('SFO - San Francisco'));
  fireEvent.click(airportOptions()[0]!);
  expect(screen.getByLabelText('From')).toHaveValue('SFO - San Francisco');
  expect(screen.getByText('San Francisco International Airport')).toBeInTheDocument();
  expect(screen.getByText('Los Angeles time')).toBeInTheDocument();
  // Leaving the field is enough when it can only be one airport.
  type('To', 'newark');
  fireEvent.blur(screen.getByLabelText('To'));
  expect(screen.getByLabelText('To')).toHaveValue('EWR - Newark');
  expect(await savedBody('Add')).toMatchObject({ start_place: 'SFO', start_zone: 'America/Los_Angeles', end_place: 'EWR', end_zone: 'America/New_York' });
});

test('a flight keeps a place that is not an airport', async () => {
  openAddPlan();
  await screen.findByLabelText('Flight');
  type('Flight', 'Charter');
  type('From', 'London');
  expect(await screen.findByText('Choose the airport, so the time zone is right.')).toBeInTheDocument();
  type('To', "Bob's airstrip");
  fireEvent.blur(screen.getByLabelText('To'));
  expect(screen.getByText('No airport found. Check the time zone.')).toBeInTheDocument();
  expect(await savedBody('Add')).toMatchObject({ start_place: 'London', end_place: "Bob's airstrip" });
});

test("a flight suggests the trip's airports and then the person's own", async () => {
  const item = { plan: { ...flight, kind: 'flight' as const, when: '', route: null, price: null, can_edit: true }, leg: null, flight: null, status: null, ride: null, version: null, starts_at: '2026-12-23T00:00:00Z', ends_at: null };
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="add-plan" data-date="2026-12-23">Add plan</button></div>');
  render(<PageActions initial={{ ...props, airports: ['EWR', 'LHR'], itinerary: { ...props.itinerary, items: [item] } }} />);
  fireEvent.click(screen.getByText('Add plan'));
  const to = await screen.findByLabelText('To');
  await act(async () => { await loadAirportNames(); });
  fireEvent.mouseDown(to);
  await waitFor(() => expect(options()).toEqual(['EWR - Newark', 'SFO - San Francisco', 'LHR - London']));
  expect(screen.getByText('On this trip')).toBeInTheDocument();
  expect(screen.getByText('From your recent flights')).toBeInTheDocument();
  fireEvent.click(airportOptions()[0]!);
  expect(to).toHaveValue('EWR - Newark');
});

test('a flight already on the trip starts a new one: the way back, or your own booking of it', async () => {
  const item = { plan: { ...flight, kind: 'flight' as const, end_zone: 'America/New_York', travelers: ['m'], when: '', route: null, price: null, can_edit: true }, leg: null, flight: 'UA 1', status: null, ride: null, version: null, starts_at: '2026-12-24T06:30:00Z', ends_at: '2026-12-24T11:45:00Z' };
  const lanes = props.travelers.map((person) => ({ ...person, detail: '', from: { at: null, on: null }, until: { at: null, on: null }, homeward: false }));
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><div id="itinerary"></div></div>');
  render(<PageActions initial={{ ...props, itinerary: { ...props.itinerary, lanes, items: [item] } }} />);

  fireEvent.click(await screen.findByRole('button', { name: /^Add return flight/ }));
  expect(await screen.findByRole('heading', { name: 'Add return flight' })).toBeInTheDocument();
  expect(screen.queryByLabelText('Kind')).toBeNull();
  expect([screen.getByLabelText('Flight'), screen.getByLabelText('Departs on')].map((input) => (input as HTMLInputElement).value)).toEqual(['United ', '2026-12-27']);
  expect(screen.getByLabelText('Mary')).toBeChecked();
  // Without a day there is no clock to compare.
  type('Departs on', '');
  expect(screen.queryByText(/ is on .* time, not /)).toBeNull();
  fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));

  fireEvent.click(screen.getByRole('button', { name: /^I'm on this flight too/ }));
  expect(await screen.findByText("Copied from Mary's booking. Add your own confirmation number.")).toBeInTheDocument();
  type('Confirmation number', 'BEN123');
  const body = await savedBody('Add');
  expect(body).toMatchObject({ kind: 'flight', title: 'United 1', start_time: '22:30', end_date: '2026-12-24', end_zone: 'America/New_York', start_place: 'SFO', end_place: 'EWR', confirmation: 'BEN123', travelers: ['b'] });
});

test('a drive needs no name, and takes that of its destination', async () => {
  openAddPlan();
  fireEvent.change(await screen.findByLabelText('Kind'), { target: { value: 'drive' } });
  type('From', 'Denver');
  type('Leaves at', '09:00');
  type('To', 'Aspen');
  type('Arrives at', '13:00');
  fireEvent.click(screen.getByLabelText('Mary'));
  expect(await savedBody('Add')).toMatchObject({ kind: 'drive', title: 'Drive to Aspen', start_place: 'Denver', end_place: 'Aspen', end_date: '2026-12-23', end_time: '13:00', travelers: ['b', 'm'] });
});

test('a drive goes by a new name when it goes somewhere else, unless it has its own', async () => {
  const drive = { ...flight, kind: 'drive', title: 'Drive to Aspen', start_place: 'Denver', end_place: 'Aspen', end_zone: 'America/Los_Angeles', travelers: ['b'] };
  openEdit(drive);
  type('To', 'Vail');
  expect(await savedBody('Save')).toMatchObject({ title: 'Drive to Vail', end_place: 'Vail' });
});

test('a rental car says who rents it, and may have several until that is decided', async () => {
  openAddPlan();
  fireEvent.change(await screen.findByLabelText('Kind'), { target: { value: 'car' } });
  type('Car', 'SUV');
  const renters = within(screen.getByRole('group', { name: 'Who rents it?' }));
  fireEvent.click(renters.getByLabelText('Benjamin'));
  fireEvent.click(renters.getByLabelText('Mary'));
  expect(await savedBody('Add')).toMatchObject({ kind: 'car', renters: ['b', 'm'] });
});

test('the flight home leaves from where they drove to', async () => {
  const items = [
    { plan: { ...flight, kind: 'flight' as const, end_place: 'ASE', end_zone: 'America/Denver', travelers: ['b'], when: '', route: null, price: null, can_edit: true }, leg: null, flight: 'UA 1', status: null, ride: null, version: null, starts_at: '2026-12-24T06:30:00Z', ends_at: '2026-12-24T11:45:00Z' },
    { plan: { ...flight, id: 'p2', kind: 'drive' as const, title: 'Drive', start_date: '2026-12-26', end_date: '2026-12-26', start_place: 'Aspen', end_place: 'Salt Lake City', travelers: ['b'], when: '', route: null, price: null, can_edit: true }, leg: null, flight: null, status: null, ride: null, version: null, starts_at: '2026-12-26T17:00:00Z', ends_at: '2026-12-27T00:00:00Z' },
  ];
  const lanes = props.travelers.map((person) => ({ ...person, detail: '', from: { at: null, on: null }, until: { at: null, on: null }, homeward: false }));
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><div id="itinerary"></div></div>');
  render(<PageActions initial={{ ...props, itinerary: { ...props.itinerary, lanes, items } }} />);
  fireEvent.click(await screen.findByRole('button', { name: /^Add return flight/ }));
  await waitFor(() => expect(screen.getByLabelText('From')).toHaveValue('SLC - Salt Lake City'));
  expect(screen.getByRole('button', { name: 'Denver time. Change' })).toBeInTheDocument();
  expect(screen.getByLabelText('To')).toHaveValue('SFO - San Francisco');
});

test('a flight in another time zone than its airport says so, and one press puts it right', async () => {
  openEdit({ ...flight, end_zone: 'America/Chicago' });
  expect(await screen.findByText('EWR is on New York time, not Chicago time.')).toBeInTheDocument();
  expect(screen.queryByText(/^SFO is on/)).toBeNull();
  fireEvent.click(screen.getByRole('button', { name: 'Use New York time' }));
  expect(screen.queryByText(/^EWR is on/)).toBeNull();
  expect(await savedBody('Save')).toMatchObject({ start_zone: 'America/Los_Angeles', end_zone: 'America/New_York' });
});

test('a ride and a rental car take the time zone of an airport in capitals', async () => {
  openAddPlan();
  fireEvent.change(await screen.findByLabelText('Kind'), { target: { value: 'ride' } });
  type('Ride', 'Home');
  type('From', 'zoo');
  type('To', 'HNL');
  expect(await screen.findByText('Honolulu time')).toBeInTheDocument();
  type('From', 'DEN');
  expect(screen.getByText('Denver time')).toBeInTheDocument();
  type('From', 'den');
  expect(screen.getByText('Honolulu time')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Honolulu time. Change' }));
  type('Time zone', 'LHR');
  expect(screen.getByLabelText('Time zone')).toHaveValue('Europe/London');
  type('Time zone', 'EST');
  expect(screen.getByLabelText('Time zone')).toHaveValue('EST');
  type('Time zone', 'Europe/London');
  fireEvent.change(screen.getByLabelText('Kind'), { target: { value: 'car' } });
  type('Car', 'SUV');
  type('Pick-up place', 'Counter 3 (PHX)');
  expect(await savedBody('Add')).toMatchObject({ kind: 'car', start_zone: 'America/Phoenix' });
});

test('a plan starts out for the usual people, until someone chooses', async () => {
  openAddPlan();
  expect(await screen.findByLabelText('Benjamin')).toBeChecked();
  fireEvent.change(screen.getByLabelText('Kind'), { target: { value: 'event' } });
  expect(screen.getByLabelText('Benjamin')).not.toBeChecked();
  fireEvent.click(screen.getByLabelText('Mary'));
  fireEvent.change(screen.getByLabelText('Kind'), { target: { value: 'flight' } });
  expect(screen.getByLabelText('Benjamin')).not.toBeChecked();
  expect(screen.getByLabelText('Mary')).toBeChecked();
});

test('someone without an address is only a traveler, and an address invites them', async () => {
  const nobody = { traveler_id: null, member_id: null, starts_on: null, ends_on: null, email: null, role: null, pending: false, invitation: null, me: false };
  const people = [{ ...nobody, traveler_id: 'b', member_id: 1, name: 'Benjamin', role: 'owner', me: true }];
  const list = (more: object[] = []) => answer(200, { people: [...people, ...more], suggestions: [], links: [] });
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="people">People</button></div>');
  render(<PageActions initial={props} />);
  fetchMock.mockImplementation(async (url: string, options?: { method?: string }) => (options?.method === 'POST' ? answer(201, { ok: true }) : url === '/trips/t1/members' ? list([{ ...nobody, traveler_id: 'j', name: 'Junior' }]) : answer(200, '<title>Christmas</title><div id="live">New page</div>')));
  fireEvent.click(screen.getByText('People'));
  const sent = () => fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST').map(([url, options]) => [url, JSON.parse(options.body)]);

  fireEvent.change(await screen.findByLabelText('Name'), { target: { value: 'Junior' } });
  fireEvent.click(screen.getByRole('button', { name: 'Add' }));
  await screen.findByText('Junior was added.');
  fireEvent.click(screen.getByRole('button', { name: 'Invite Junior' }));
  fireEvent.change(screen.getByLabelText('Email address'), { target: { value: 'j@example.test' } });
  fireEvent.click(screen.getByRole('button', { name: 'Send invitation' }));
  await screen.findByText('j@example.test was invited.');
  expect(sent()).toEqual([
    ['/trips/t1/travelers', { name: 'Junior' }],
    ['/trips/t1/members', { email: 'j@example.test', role: 'editor', traveler_id: 'j', traveler_name: null }],
  ]);
});

test('the owner makes a link for someone, copies it and cancels it', async () => {
  const people = [{ traveler_id: 'b', member_id: 1, name: 'Benjamin', starts_on: null, ends_on: null, email: null, role: 'owner', pending: false, invitation: null, me: true }];
  const url = 'https://trips.example.test/join/ABCD-EFGH';
  const link = { id: 7, url, name: 'Kath', role: 'editor', used: false, expires_at: '2027-01-06T12:00:00+00:00' };
  let links: object[] = [];
  const writeText = jest.fn().mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error('no'));
  Object.assign(navigator, { clipboard: { writeText } });
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="people">People</button></div>');
  render(<PageActions initial={props} />);
  fetchMock.mockImplementation(async (address: string, options?: { method?: string }) => {
    if (options?.method === 'POST') {
      links = [link, { ...link, id: 8, url: null, name: null, used: true }];
      return answer(201, { link });
    }
    if (options?.method === 'DELETE') {
      links = [];
      return answer(204, '');
    }
    return address === '/trips/t1/members' ? answer(200, { people, suggestions: [], links }) : answer(200, '<title>Christmas</title><div id="live">New page</div>');
  });
  fireEvent.click(screen.getByText('People'));

  fireEvent.change(await screen.findByLabelText('Name'), { target: { value: 'Kath' } });
  fireEvent.click(screen.getByLabelText('Give me a link to send instead of an email'));
  expect(screen.queryByLabelText('Email address')).toBeNull();
  fireEvent.click(screen.getByRole('button', { name: 'Make a link' }));
  expect(await screen.findByLabelText('Link for Kath')).toHaveValue(url);
  expect(screen.getByText('Used, but they have not opened Trips yet')).toBeInTheDocument();
  const [address, options] = fetchMock.mock.calls.find(([, sent]) => sent?.method === 'POST') ?? [];
  expect([address, JSON.parse(options.body)]).toEqual(['/trips/t1/links', { role: 'editor', traveler_id: null, traveler_name: 'Kath' }]);

  fireEvent.click(screen.getByRole('button', { name: 'Copy Link for Kath' }));
  await screen.findByText('Copied.');
  expect(writeText).toHaveBeenCalledWith(url);
  fireEvent.click(screen.getByRole('button', { name: 'Copy Link for Kath' }));
  await screen.findByText('Could not copy the link. Select it and copy it yourself.');

  fireEvent.click(screen.getByRole('button', { name: 'Cancel Link for Kath' }));
  await screen.findByText('The link no longer works.');
  expect(screen.queryByLabelText('Link for Kath')).toBeNull();
});

test('a refused plan stays open with what was typed and says why', async () => {
  openAddPlan();
  fireEvent.change(await screen.findByLabelText('Flight'), { target: { value: 'United 1234' } });
  fetchMock.mockResolvedValueOnce(answer(422, { message: 'The end is before the start.', errors: { end_date: ['The end is before the start.'] } }));
  fireEvent.click(screen.getByRole('button', { name: 'Add' }));

  expect(await screen.findByRole('alert')).toHaveTextContent('The end is before the start.');
  expect(screen.getByLabelText('Arrives on')).toHaveAttribute('aria-invalid', 'true');
  expect(screen.getByLabelText('Flight')).toHaveValue('United 1234');
});

test('a comment shows at once, and its text comes back if it was not saved', async () => {
  render(<Comments base='/trips/t1' isOwner={false} emails initial={[]} />);
  const box = screen.getByLabelText('Add a comment');
  let finish: (value: unknown) => void = () => undefined;
  fetchMock.mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
  fireEvent.change(box, { target: { value: 'See you there' } });
  fireEvent.click(screen.getByRole('button', { name: 'Comment' }));

  expect(screen.getByRole('listitem')).toHaveTextContent('See you there');
  expect(box).toHaveValue('');
  fireEvent.change(box, { target: { value: 'And bring a coat' } });
  await act(async () => { finish(answer(500, {})); });
  expect(box).toHaveValue('See you there\n\nAnd bring a coat');
  expect(screen.queryByRole('listitem')).toBeNull();
  expect(screen.getByRole('alert')).toBeInTheDocument();
});

test('comment emails are turned off at once, and back on if that was not saved', async () => {
  render(<Comments base='/trips/t1' isOwner={false} emails initial={[]} />);
  const box = screen.getByLabelText('Email me about new comments');
  expect(box).toBeChecked();
  fetchMock.mockResolvedValueOnce(answer(200, { ok: true }));
  await act(async () => {
    fireEvent.click(box);
    // Not again before the first is saved: the two could arrive in the wrong order.
    await Promise.resolve();
  });
  expect([fetchMock.mock.calls[0][0], sentBody(0)]).toEqual(['/trips/t1/comment-emails', { on: false }]);
  expect(box).not.toBeChecked();
  expect(box).toBeEnabled();

  fetchMock.mockResolvedValueOnce(answer(500, {}));
  await act(async () => { fireEvent.click(box); });
  expect(box).not.toBeChecked();
  expect(screen.getByRole('alert')).toBeInTheDocument();
});

test('an email choice waits for the one before it, and only travelers have one about rides', async () => {
  const { rerender } = render(<Comments base='/trips/t1' isOwner={false} emails rideEmails initial={[]} />);
  let finish: (value: unknown) => void = () => undefined;
  fetchMock.mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
  const box = screen.getByLabelText('Email me when my rides change');
  fireEvent.click(box);
  expect(box).toBeDisabled();
  await act(async () => { finish(answer(200, { ok: true })); });
  expect(box).toBeEnabled();
  expect([fetchMock.mock.calls[0][0], sentBody(0)]).toEqual(['/trips/t1/ride-emails', { on: false }]);
  rerender(<Comments base='/trips/t1' isOwner={false} emails initial={[]} />);
  expect(screen.queryByLabelText('Email me when my rides change')).toBeNull();
});

test('a refresh brings the comments of others, and keeps the draft and what was done here meanwhile', async () => {
  const comment = (id: number, body: string) => ({ id, author: 'Mary', mine: true, body, at: '2026-12-24T00:00:00Z' });
  const page = (...comments: object[]) => {
    const section = document.createElement('section');
    section.id = 'comments';
    section.dataset.comments = JSON.stringify(comments);

    return answer(200, `<title>Christmas</title><div id="live"></div>${section.outerHTML}`);
  };
  document.body.insertAdjacentHTML('beforeend', '<div id="live"></div>');
  render(<Comments base='/trips/t1' isOwner emails initial={[comment(1, 'One')]} />);
  const shown = () => screen.queryAllByRole('listitem').map((item) => item.lastChild?.textContent);
  const box = screen.getByLabelText('Add a comment');
  fireEvent.change(box, { target: { value: 'A draft' } });
  fetchMock.mockResolvedValueOnce(page(comment(1, 'One'), comment(2, 'Two')));
  await act(async () => { await refreshLive(); });
  expect(shown()).toEqual(['One', 'Two']);
  expect(box).toHaveValue('A draft');

  // Posted and deleted after the page was asked for: its answer does not know.
  let finish: (value: unknown) => void = () => undefined;
  fetchMock.mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
  const refreshed = refreshLive();
  await new Promise((resolve) => { setTimeout(resolve, 5); });
  fetchMock.mockResolvedValueOnce(answer(201, comment(3, 'A draft'))).mockResolvedValueOnce(answer(204, ''));
  await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Comment' })); });
  await act(async () => { fireEvent.click(screen.getAllByRole('button', { name: /^Delete/ })[0]!); });
  await act(async () => { finish(page(comment(1, 'One'), comment(2, 'Two'))); await refreshed; });
  expect(shown()).toEqual(['Two', 'A draft']);

  // Someone deleted it since: the next answer knows better.
  await new Promise((resolve) => { setTimeout(resolve, 5); });
  fetchMock.mockResolvedValueOnce(page(comment(2, 'Two')));
  await act(async () => { await refreshLive(); });
  expect(shown()).toEqual(['Two']);
});

test('someone makes a link for their calendar and turns it off', async () => {
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="calendar">Calendar</button></div>');
  render(<PageActions initial={props} />);
  fetchMock.mockResolvedValueOnce(answer(200, { url: null })).mockResolvedValueOnce(answer(200, { url: 'https://trips.example.test/api/calendars/abc.ics' })).mockResolvedValueOnce(answer(200, { url: null }));
  fireEvent.click(screen.getByText('Calendar'));
  fireEvent.click(await screen.findByRole('button', { name: 'Make a link' }));
  expect(await screen.findByRole('link', { name: 'Open in your calendar app' })).toHaveAttribute('href', 'webcal://trips.example.test/api/calendars/abc.ics');
  fireEvent.click(screen.getByRole('button', { name: 'turn it off' }));
  await screen.findByRole('button', { name: 'Make a link' });
  expect(fetchMock.mock.calls.map(([url, { method }]) => `${method} ${url}`)).toEqual(['GET /trips/t1/calendar', 'POST /trips/t1/calendar', 'DELETE /trips/t1/calendar']);
});

test('someone makes the link for anyone to look at the trip, and turns it off', async () => {
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="share">Share</button></div>');
  render(<PageActions initial={{ ...props, isOwner: false, canEdit: false }} />);
  fetchMock.mockResolvedValueOnce(answer(200, { url: null })).mockResolvedValueOnce(answer(200, { url: 'https://trips.example.test/shared/abc' })).mockResolvedValueOnce(answer(200, { url: null }));
  fireEvent.click(screen.getByText('Share'));
  // Opening the dialog shares nothing yet.
  fireEvent.click(await screen.findByRole('button', { name: 'Make a link' }));
  expect(await screen.findByLabelText('Link for anyone')).toHaveValue('https://trips.example.test/shared/abc');
  fireEvent.click(screen.getByRole('button', { name: 'Turn it off' }));
  await screen.findByRole('button', { name: 'Make a link' });
  expect(fetchMock.mock.calls.map(([url, { method }]) => `${method} ${url}`)).toEqual(['GET /trips/t1/share', 'POST /trips/t1/share', 'DELETE /trips/t1/share']);
});

test('a person saves their own AI key in settings', async () => {
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="ai-key">Add key</button></div>');
  render(<PageActions initial={{ page: 'settings', providers: { anthropic: 'Claude', gemini: 'Gemini' }, shared: null }} />);
  fireEvent.click(screen.getByText('Add key'));
  fireEvent.change(await screen.findByLabelText('AI service'), { target: { value: 'gemini' } });
  fireEvent.change(screen.getByLabelText('API key'), { target: { value: 'my-own-key-0123456789' } });
  fetchMock.mockResolvedValueOnce(answer(200, { ok: true }));
  fetchMock.mockResolvedValueOnce(answer(200, '<title>Settings</title><div id="live">Gemini key saved</div>'));
  fireEvent.click(screen.getByRole('button', { name: 'Save key' }));

  await screen.findByText('Gemini key saved');
  expect(fetchMock.mock.calls[0][0]).toBe('/ai-key');
  expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ provider: 'gemini', key: 'my-own-key-0123456789' });
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
});

test('the trip shows its address and points to settings for the key', async () => {
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="mail">Forward emails</button></div>');
  render(<PageActions initial={{ ...props, mail: { address: 'trip-abc@trips.example.test', source: 'none' } }} />);
  fireEvent.click(screen.getByText('Forward emails'));
  expect(await screen.findByLabelText('This trip’s address')).toHaveValue('trip-abc@trips.example.test');
  expect(screen.getByRole('link', { name: 'Add it in Settings' })).toHaveAttribute('href', '/settings');
  expect(screen.queryByLabelText('API key')).toBeNull();
});

test('an administrator changes the daily limit without typing the key again', async () => {
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="shared-ai-key">Change</button></div>');
  render(<PageActions initial={{ page: 'settings', providers: { anthropic: 'Claude' }, shared: { provider: 'anthropic', daily_limit_cents: 25 } }} />);
  fireEvent.click(screen.getByText('Change'));
  const limit = await screen.findByLabelText('Daily limit for each person, in US dollars');
  expect(limit).toHaveValue('0.25');
  fireEvent.change(limit, { target: { value: 'a dollar' } });
  fireEvent.click(screen.getByRole('button', { name: 'Save' }));
  expect(await screen.findByText('Enter an amount such as 0.25.')).toBeInTheDocument();
  expect(fetchMock).not.toHaveBeenCalled();

  fireEvent.change(limit, { target: { value: '1.50' } });
  fetchMock.mockResolvedValueOnce(answer(200, { ok: true }));
  fetchMock.mockResolvedValueOnce(answer(200, '<title>Settings</title><div id="live">Saved</div>'));
  fireEvent.click(screen.getByRole('button', { name: 'Save' }));
  await screen.findByText('Saved');
  expect(sentBody(0)).toEqual({ provider: 'anthropic', key: null, daily_limit_cents: 150 });
});

const pickup = { plan_id: 'f1', edge: 'end', ride_id: null, version: 'v1', title: 'Ride from EWR', detail: 'Benjamin arrives on Wednesday, Dec 23 at 4:25 PM.', choice: 'open', driver_id: null, driver_name: null, route: null, drivers: [{ id: 'm', name: 'Mary' }] };

function openRide(ride: object, plan?: object) {
  const button = document.createElement('button');
  Object.assign(button.dataset, { action: 'ride', ride: JSON.stringify(ride), ...(plan ? { plan: JSON.stringify(plan) } : {}) });
  button.textContent = 'Add ride from EWR';
  const live = document.createElement('div');
  live.id = 'live';
  live.append(button);
  document.body.append(live);
  render(<PageActions initial={props} />);
  fireEvent.click(button);
}

test('a place for a ride asks who is driving, and someone else needs a name', async () => {
  openRide(pickup);
  expect(await screen.findByLabelText('Mary')).not.toBeChecked();
  expect(screen.queryByLabelText('Not decided yet')).toBeNull();
  expect(screen.queryByRole('button', { name: 'Time and details' })).toBeNull();
  fireEvent.click(screen.getByLabelText('Someone else'));
  fireEvent.change(screen.getByLabelText('Their name'), { target: { value: 'Uncle Bob' } });
  fireEvent.click(screen.getByLabelText('Mary'));
  expect(screen.queryByLabelText('Their name')).toBeNull();

  fetchMock.mockResolvedValueOnce(answer(200, { ok: true }));
  fetchMock.mockResolvedValueOnce(answer(200, '<title>Christmas</title><div id="live">Mary picks up Benjamin</div>'));
  fireEvent.click(screen.getByRole('button', { name: 'Save' }));
  await screen.findByText('Mary picks up Benjamin');
  expect(fetchMock.mock.calls[0].slice(0, 1)).toEqual(['/trips/t1/rides']);
  expect(sentBody(0)).toEqual({ plan_id: 'f1', edge: 'end', ride_id: null, version: 'v1', choice: 'driver', driver_id: 'm', driver_name: null, route: null });
});

test('public transit says which line', async () => {
  openRide({ ...pickup, choice: 'transit', ride_id: 'r1', route: 'NJ Transit' });
  expect(await screen.findByLabelText('Public transit')).toBeChecked();
  expect(screen.getByLabelText('Line or route')).toHaveValue('NJ Transit');
  type('Line or route', 'AirTrain, then NJ Transit');
  expect(await savedBody('Save')).toMatchObject({ choice: 'transit', driver_name: null, route: 'AirTrain, then NJ Transit' });
});

test('"no ride needed" can be changed, and a ride opens its details', async () => {
  openRide({ ...pickup, choice: 'none' });
  expect(await screen.findByLabelText('No ride needed')).toBeChecked();
  fetchMock.mockResolvedValueOnce(answer(422, { message: 'That ride has changed since you opened this.', errors: { plan: ['That ride has changed since you opened this.'] } }));
  fetchMock.mockResolvedValueOnce(answer(200, '<title>Christmas</title><div id="live">Mary picks up Benjamin</div>'));
  fireEvent.click(screen.getByLabelText('Not decided yet'));
  fireEvent.click(screen.getByRole('button', { name: 'Save' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('has changed');
  expect(sentBody(0)).toMatchObject({ choice: 'open', driver_id: null });
  // The page behind it now shows what someone else chose, for when it is opened again.
  expect(document.getElementById('live')).toHaveTextContent('Mary picks up Benjamin');
});

test('the fields most people skip stay closed until they are needed', async () => {
  const plan = { id: 'r1', kind: 'ride', title: 'Mary picks up Benjamin', start_date: '2026-12-23', start_time: '16:50', start_zone: 'America/New_York', end_date: null, end_time: null, end_zone: null, start_place: 'EWR', end_place: null, provider: null, confirmation: null, price_cents: null, currency: null, notes: null, travelers: ['b', 'm'], follows: true };
  openRide({ ...pickup, choice: 'driver', driver_id: 'm', ride_id: 'r1' }, plan);
  fireEvent.click(await screen.findByRole('button', { name: 'Time and details' }));
  expect(await screen.findByText('New York time')).toBeInTheDocument();
  expect(screen.queryByLabelText('Notes')).toBeNull();
  expect(screen.queryByLabelText('Time zone')).toBeNull();
  fetchMock.mockResolvedValueOnce(answer(422, { message: 'Choose a time zone.', errors: { start_zone: ['Choose a time zone.'] } }));
  fireEvent.click(screen.getByRole('button', { name: 'Save' }));
  expect(await screen.findByLabelText('Time zone')).toHaveAttribute('aria-invalid', 'true');
});
