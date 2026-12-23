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

const trip = { title: 'Christmas', traveler: 'Benjamin', destination: null, starts_on: '2026-12-23', ends_on: '2026-12-27', show_confirmations: false, show_prices: false };
const props = { page: 'trip' as const, id: 't1', base: '/trips/t1', title: 'Christmas', trip, mail: null, isOwner: true, companions: [{ id: 't2', name: 'Mary' }] };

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
  expect(sentBody(0)).toMatchObject({ kind: 'flight', title: 'United 1234', start_date: '2026-12-24', end_date: '2026-12-24', end_time: null, price_cents: null, currency: null, travelers: [] });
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
  render(<Comments base='/trips/t1' isOwner={false} initial={[]} />);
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

test('a person saves their own AI key in settings', async () => {
  document.body.insertAdjacentHTML('beforeend', '<div id="live"><button data-action="ai-key">Add key</button></div>');
  render(<PageActions initial={{ page: 'settings', providers: { anthropic: 'Claude', gemini: 'Gemini' } }} />);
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
  render(<PageActions initial={{ ...props, mail: { address: 'trip-abc@trips.example.test', has_key: false } }} />);
  fireEvent.click(screen.getByText('Forward emails'));
  expect(await screen.findByLabelText('This trip’s address')).toHaveValue('trip-abc@trips.example.test');
  expect(screen.getByRole('link', { name: 'Add it in Settings' })).toHaveAttribute('href', '/settings');
  expect(screen.queryByLabelText('API key')).toBeNull();
});
