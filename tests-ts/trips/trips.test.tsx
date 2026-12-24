import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { Comments } from '@/trips/Comments';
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
const props = { page: 'trip' as const, id: 't1', base: '/trips/t1', title: 'Christmas', trip, mail: null, isOwner: true, canEdit: true, travelers: [{ id: 'b', name: 'Benjamin' }, { id: 'm', name: 'Mary' }], me: 'b', zone: null };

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
  expect(screen.getByLabelText('Arrives on')).toHaveValue('2026-12-24');

  fetchMock.mockResolvedValueOnce(answer(201, { id: 'p1' }));
  fetchMock.mockResolvedValueOnce(answer(200, '<title>Christmas</title><div id="live">United 1234 is here</div>'));
  fireEvent.click(screen.getByRole('button', { name: 'Add' }));

  await screen.findByText('United 1234 is here');
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  expect(fetchMock.mock.calls[0][0]).toBe('/trips/t1/plans');
  expect(sentBody(0)).toMatchObject({ kind: 'flight', title: 'United 1234', start_date: '2026-12-24', end_date: '2026-12-24', end_time: null, price_cents: null, currency: null, travelers: ['b'] });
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
  await act(async () => { fireEvent.click(box); });
  expect([fetchMock.mock.calls[0][0], sentBody(0)]).toEqual(['/trips/t1/comment-emails', { on: false }]);
  expect(box).not.toBeChecked();

  fetchMock.mockResolvedValueOnce(answer(500, {}));
  await act(async () => { fireEvent.click(box); });
  expect(box).not.toBeChecked();
  expect(screen.getByRole('alert')).toBeInTheDocument();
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

const pickup = { plan_id: 'f1', edge: 'end', ride_id: null, title: 'Ride from EWR', detail: 'Benjamin arrives on Wednesday, Dec 23 at 4:25 PM.', choice: 'open', driver_id: null, driver_name: null, drivers: [{ id: 'm', name: 'Mary' }] };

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
  expect(sentBody(0)).toEqual({ plan_id: 'f1', edge: 'end', ride_id: null, choice: 'driver', driver_id: 'm', driver_name: null });
});

test('"no ride needed" can be changed, and a ride opens its details', async () => {
  openRide({ ...pickup, choice: 'none' });
  expect(await screen.findByLabelText('No ride needed')).toBeChecked();
  fetchMock.mockResolvedValueOnce(answer(422, { message: 'That ride has changed since you opened this.', errors: { plan: ['That ride has changed since you opened this.'] } }));
  fireEvent.click(screen.getByLabelText('Not decided yet'));
  fireEvent.click(screen.getByRole('button', { name: 'Save' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('has changed');
  expect(sentBody(0)).toMatchObject({ choice: 'open', driver_id: null });
});

test('the fields most people skip stay closed until they are needed', async () => {
  const plan = { id: 'r1', kind: 'ride', title: 'Mary picks up Benjamin', start_date: '2026-12-23', start_time: '16:50', start_zone: 'America/New_York', end_date: null, end_time: null, end_zone: null, start_place: 'EWR', end_place: null, provider: null, confirmation: null, price_cents: null, currency: null, notes: null, travelers: ['b', 'm'], follows: true };
  openRide({ ...pickup, choice: 'driver', driver_id: 'm', ride_id: 'r1' }, plan);
  fireEvent.click(await screen.findByRole('button', { name: 'Time and details' }));
  expect(await screen.findByText('New York time')).toBeInTheDocument();
  expect(screen.queryByLabelText('Notes')).toBeNull();
  fetchMock.mockResolvedValueOnce(answer(422, { message: 'Choose a time zone.', errors: { start_zone: ['Choose a time zone.'] } }));
  fireEvent.click(screen.getByRole('button', { name: 'Save' }));
  expect(await screen.findByLabelText('Time zone')).toHaveAttribute('aria-invalid', 'true');
});
