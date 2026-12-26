import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { legOf, price, when } from '@/trips/card';
import { Comments } from '@/trips/Comments';
import { changedParts, combine, describe as say, type PlanBody, tidy } from '@/trips/offline/changes';
import { connection } from '@/trips/offline/connection';
import { preview } from '@/trips/offline/preview';
import { resolve, save, sendWaiting } from '@/trips/offline/send';
import { sync } from '@/trips/offline/sync';
import { since, SyncBar } from '@/trips/offline/SyncBar';
import { type Change, countAll, dropEverything, newId, open, queue, waiting, type What } from '@/trips/offline/waiting';
import type { ItineraryData } from '@/trips/types';

const dinner: PlanBody = { kind: 'event', title: 'Dinner', start_date: '2026-12-24', start_time: '18:00', start_zone: 'America/New_York', end_date: null, end_time: null, end_zone: null, start_place: null, end_place: null, provider: null, confirmation: null, price_cents: null, currency: null, notes: null, travelers: [] };
const body = (more: Partial<PlanBody> = {}): PlanBody => ({ ...dinner, ...more });
const edit = (more: Partial<PlanBody>, before = dinner): What => ({ is: 'edit', before, body: { ...before, ...more }, version: 'v1', sent: null });
const change = (what: What, more: Partial<Change> = {}): Change => ({ id: 'p1', trip: 't1', tripTitle: 'Christmas', names: { b: 'Benjamin', m: 'Mary' }, at: '2026-12-24T00:00:00Z', rev: 0, tried: false, problem: null, what, ...more });

const answer = (status: number, data: unknown = null) => ({ ok: status < 400, status, redirected: false, text: async () => (data === null ? '' : JSON.stringify(data)) });
const theyHave = (more: Partial<PlanBody>, version = 'v2') => answer(409, { message: 'Someone else changed this plan.', plan: { id: 'p1', ...body(more) }, version });
const fetchMock = jest.fn();
const sent = (call: number) => ({ to: `${fetchMock.mock.calls[call][1].method} ${fetchMock.mock.calls[call][0]}`, body: JSON.parse(fetchMock.mock.calls[call][1].body ?? 'null') });
const goOffline = () => fetchMock.mockRejectedValue(new TypeError('Failed to fetch'));

beforeEach(() => {
  fetchMock.mockReset();
  globalThis.fetch = fetchMock;
  localStorage.clear();
  open('1');
  connection.set('online');
});

describe('combining two changes', () => {
  test('different parts go together, and the same change twice is no clash', () => {
    expect(combine(dinner, body({ title: 'Late dinner' }), body({ notes: 'Bring wine' }))).toEqual({ body: body({ title: 'Late dinner', notes: 'Bring wine' }), clashes: [] });
    expect(combine(dinner, body({ title: 'Late dinner' }), body({ title: 'Late dinner' })).clashes).toEqual([]);
  });

  test('the same part changed twice is a clash, and a date and its time are one part', () => {
    expect(combine(dinner, body({ start_time: '19:00' }), body({ start_date: '2026-12-25' })).clashes).toEqual(['Dates and times']);
  });

  test('ways of writing the same are not a change', () => {
    expect(changedParts(tidy(body({ notes: '', end_time: '', end_zone: 'America/New_York', title: ' Dinner ', currency: 'USD' })), dinner)).toEqual([]);
    expect(changedParts(tidy(body({ travelers: ['m', 'b'] })), body({ travelers: ['b', 'm'] }))).toEqual([]);
    const { travelers: _, ...unsaid } = dinner;
    expect(combine(dinner, { ...unsaid, title: 'Late dinner' }, body({ travelers: ['m'] })).body).toEqual(body({ title: 'Late dinner', travelers: ['m'] }));
  });

  test('who rents a car is a part of its own, which only a car that says so has', () => {
    const car = body({ kind: 'car', renters: ['b', 'm'] });
    expect(combine(car, { ...car, renters: ['m'] }, { ...car, notes: 'Snow tires' })).toEqual({ body: { ...car, renters: ['m'], notes: 'Snow tires' }, clashes: [] });
    expect(combine(car, { ...car, renters: ['m'] }, { ...car, renters: ['b'] }).clashes).toEqual(['Who rents it']);
    // A page from before cars had renters does not say, and nor does a ride that becomes a car.
    const { renters: _, ...unsaid } = car;
    expect(changedParts(car, unsaid)).toEqual([]);
    expect(changedParts(unsaid, { ...car, renters: [] })).toEqual([]);
    expect(combine(unsaid, car, { ...car, renters: [], notes: 'Snow tires' })).toEqual({ body: { ...car, notes: 'Snow tires' }, clashes: [] });
    expect(combine(unsaid, { ...car, renters: [] }, { ...car, renters: ['m'] }).body.renters).toEqual(['m']);
    expect(combine(unsaid, car, { ...car, renters: ['m'] }).clashes).toEqual(['Who rents it']);
    expect(combine(body({ kind: 'ride' }), car, body({ kind: 'ride', notes: 'At noon' })).body).toEqual({ ...car, notes: 'At noon' });
    expect(tidy({ ...car, kind: 'ride' })).not.toHaveProperty('renters');
  });

  test('the part of the trip is kept by a page that does not know of any', () => {
    expect(changedParts(body({ part_id: 'aspen' }), dinner)).toEqual([]);
    expect(changedParts(dinner, body({ part_id: null }))).toEqual([]);
    expect(combine(dinner, body({ title: 'Late dinner' }), body({ part_id: 'aspen' })).body).toEqual(body({ title: 'Late dinner', part_id: 'aspen' }));
    expect(combine(dinner, body({ part_id: 'aspen' }), body({ part_id: 'slc' })).clashes).toEqual(['Part of the trip']);
    expect(say(body({ part_id: 'aspen' }), 'Part of the trip', { aspen: 'Aspen' })).toBe('Aspen');
  });

  test('a part is said in words', () => {
    expect(say(dinner, 'Dates and times', {})).toBe('2026-12-24 18:00');
    expect(say(body({ price_cents: 1250, currency: 'EUR' }), 'Price', {})).toBe('12.50 EUR');
    expect(say(body({ travelers: ['m'] }), 'Who it is for', { m: 'Mary' })).toBe('Mary');
    expect(say(body({ kind: 'car', renters: ['b', 'm'] }), 'Who rents it', { b: 'Benjamin', m: 'Mary' })).toBe('Benjamin or Mary');
    expect(say(dinner, 'Notes', {})).toBe('none');
  });
});

describe('what waits', () => {
  test('several changes to one plan are one, from what was there first', () => {
    queue(change(edit({ title: 'Late dinner' })));
    queue(change(edit({ title: 'Late dinner', notes: 'Wine' }, body({ title: 'Late dinner' }))));
    expect(waiting.get()).toHaveLength(1);
    expect(waiting.get()[0]?.what).toEqual({ is: 'edit', before: dinner, body: body({ title: 'Late dinner', notes: 'Wine' }), version: 'v1', sent: null });
    // Back to what it was: nothing to send.
    queue(change(edit({ title: 'Dinner' }, body({ title: 'Late dinner' }))));
    expect(waiting.get()).toEqual([]);
  });

  test('a new plan that is changed is still one new plan, and deleting it leaves nothing', () => {
    queue(change({ is: 'add', body: dinner, sent: null }));
    queue(change(edit({ title: 'Late dinner' })));
    expect(waiting.get()[0]?.what).toEqual({ is: 'add', body: body({ title: 'Late dinner' }), sent: null });
    queue(change({ is: 'delete', body: dinner, version: null }));
    expect(waiting.get()).toEqual([]);
  });

  test('a new plan that may have arrived is deleted on the server too', () => {
    queue(change({ is: 'add', body: dinner, sent: null }, { tried: true }));
    queue(change({ is: 'delete', body: dinner, version: null }));
    expect(waiting.get()[0]?.what).toEqual({ is: 'delete', body: dinner, version: null });
  });

  test('it is kept by person, and signing out drops it all', () => {
    queue(change({ is: 'add', body: dinner, sent: null }));
    open('2');
    expect(waiting.get()).toEqual([]);
    expect(countAll()).toBe(1);
    open('1');
    expect(waiting.get()).toHaveLength(1);
    dropEverything();
    expect(countAll()).toBe(0);
  });

  test('ids are what the server takes: 26 letters, in order of time', () => {
    expect(newId()).toMatch(/^[0-7][0-9a-hjkmnp-tv-z]{25}$/);
    expect(newId()).not.toBe(newId());
  });
});

describe('sending', () => {
  test('a Wi-Fi sign-in page cannot acknowledge a deletion, even on a retry', async () => {
    const portal = { ...answer(200), text: async () => '<html>Buy Wi-Fi</html>' };
    fetchMock.mockResolvedValueOnce(portal).mockResolvedValueOnce(portal);
    expect(await save(change({ is: 'delete', body: dinner, version: 'v1' }))).toBe(false);
    expect(connection.get()).toBe('offline');
    expect(await sendWaiting()).toBe(false);
    expect(waiting.get()).toMatchObject([{ id: 'p1', problem: null }]);
    fetchMock.mockResolvedValueOnce(answer(200, { user: '1', csrf: 'fresh', trips: [], current: [], build: 'b' })).mockResolvedValueOnce(answer(204));
    await sync();
    expect(connection.get()).toBe('online');
    expect(sent(3)).toEqual(sent(0));
    expect(waiting.get()).toEqual([]);
  });

  test.each([answer(200, {}), answer(204), answer(503), { ...answer(200), text: async () => '<html>Wi-Fi</html>' }])('an incomplete state leaves the queue alone (%#)', async (response) => {
    queue(change(edit({ title: 'Late dinner' })));
    fetchMock.mockResolvedValueOnce(response);
    await sync();
    expect(connection.get()).toBe('offline');
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(waiting.get()).toMatchObject([{ id: 'p1', tried: false }]);
  });

  test('a stalled state response goes offline even if Wi-Fi stays connected', async () => {
    jest.useFakeTimers();
    try {
      fetchMock.mockImplementationOnce(async (_url: string, { signal }: RequestInit) => ({
        ...answer(200), text: () => new Promise((_resolve, reject) => signal?.addEventListener('abort', () => reject(new Error('timeout')))),
      }));
      const checking = sync();
      await jest.advanceTimersByTimeAsync(4000);
      await checking;
      expect(connection.get()).toBe('offline');
    } finally {
      jest.useRealTimers();
    }
  });

  test('incomplete acknowledgements cannot drop edits or comments', async () => {
    queue(change(edit({ title: 'Late dinner' })));
    queue(change({ is: 'comment', text: 'Hi' }, { id: 'c1' }));
    fetchMock.mockResolvedValueOnce(answer(200, {}));
    expect(await sendWaiting()).toBe(false);
    expect(waiting.get()).toHaveLength(2);
    fetchMock.mockResolvedValueOnce(answer(200, { version: 'v2' })).mockResolvedValueOnce(answer(200, {}));
    expect(await sendWaiting()).toBe(true);
    expect(waiting.get()).toMatchObject([{ id: 'c1', problem: null }]);
  });

  test('without a connection it waits, and then goes in order', async () => {
    goOffline();
    expect(await save(change({ is: 'add', body: dinner, sent: null }))).toBe(false);
    expect(connection.get()).toBe('offline');
    expect(await save(change({ is: 'comment', text: 'Hi' }, { id: 'c1' }))).toBe(false);
    expect(fetchMock).toHaveBeenCalledTimes(1);

    fetchMock.mockReset();
    fetchMock.mockResolvedValueOnce(answer(201, { id: 'p1', version: 'v1' })).mockResolvedValueOnce(answer(201, { id: 7 }));
    expect(await sendWaiting()).toBe(true);
    expect([sent(0), sent(1)]).toEqual([{ to: 'POST /trips/t1/plans', body: { ...dinner, id: 'p1' } }, { to: 'POST /trips/t1/comments', body: { body: 'Hi', id: 'c1' } }]);
    expect(waiting.get()).toEqual([]);
  });

  test('what the server refuses at the form is said there, and nothing waits', async () => {
    fetchMock.mockResolvedValueOnce(answer(422, { message: 'No.', errors: { title: ['Too long.'] } }));
    await expect(save(change({ is: 'add', body: dinner, sent: null }))).rejects.toMatchObject({ fields: { title: 'Too long.' } });
    expect(waiting.get()).toEqual([]);
  });

  test('someone else changed another part: both are saved without asking', async () => {
    fetchMock.mockResolvedValueOnce(theyHave({ notes: 'Bring wine' })).mockResolvedValueOnce(answer(200, { id: 'p1', version: 'v3' }));
    expect(await save(change(edit({ title: 'Late dinner' })))).toBe(true);
    expect(sent(1).body).toEqual({ ...body({ title: 'Late dinner', notes: 'Bring wine' }), version: 'v2' });
  });

  test.each([['mine', '19:00'], ['theirs', '20:00']] as const)('someone else changed the same part: the person chooses %s', async (choice, time) => {
    fetchMock.mockResolvedValueOnce(theyHave({ start_time: '20:00', notes: 'Bring wine' }));
    expect(await save(change(edit({ start_time: '19:00', title: 'Late dinner' })))).toBe(false);
    expect(waiting.get()[0]?.problem).toMatchObject({ is: 'clash', parts: ['Dates and times'], version: 'v2' });
    // It waits for the answer.
    expect(await sendWaiting()).toBe(false);
    expect(fetchMock).toHaveBeenCalledTimes(1);

    resolve(waiting.get()[0]!, choice);
    fetchMock.mockResolvedValueOnce(answer(200, { id: 'p1', version: 'v3' }));
    expect(await sendWaiting()).toBe(true);
    // What only one of them changed is kept either way.
    expect(sent(1).body).toEqual({ ...body({ start_time: time, title: 'Late dinner', notes: 'Bring wine' }), version: 'v2' });
    expect(waiting.get()).toEqual([]);
  });

  test('a change that arrived without an answer is not a clash with itself', async () => {
    goOffline();
    await save(change(edit({ title: 'Late dinner' })));
    queue(change(edit({ title: 'Very late dinner' }, body({ title: 'Late dinner' }))));
    fetchMock.mockReset();
    fetchMock.mockResolvedValueOnce(theyHave({ title: 'Late dinner' })).mockResolvedValueOnce(answer(200, { id: 'p1', version: 'v3' }));
    expect(await sendWaiting()).toBe(true);
    expect(sent(1).body).toMatchObject({ title: 'Very late dinner', version: 'v2' });
  });

  test('a change made while the last one is on its way is sent after it, without undoing what someone else did', async () => {
    queue(change(edit({ title: 'Late dinner' })));
    let reply: (value: unknown) => void = () => {};
    fetchMock.mockResolvedValueOnce(theyHave({ notes: 'Bring wine' })).mockReturnValueOnce(new Promise((done) => { reply = done; }));
    const sending = sendWaiting();
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
    queue(change(edit({ title: 'Late dinner', start_place: 'Home' }, body({ title: 'Late dinner' }))));
    fetchMock.mockResolvedValueOnce(answer(200, { id: 'p1', version: 'v4' }));
    reply(answer(200, { id: 'p1', version: 'v3' }));
    await sending;
    expect(sent(2).body).toEqual({ ...body({ title: 'Late dinner', start_place: 'Home', notes: 'Bring wine' }), version: 'v3' });
    expect(waiting.get()).toEqual([]);
  });

  test('an edit of a new plan that may have arrived follows it, together with what someone else changed there', async () => {
    goOffline();
    await save(change({ is: 'add', body: dinner, sent: null }));
    queue(change(edit({ title: 'Late dinner' })));
    fetchMock.mockReset();
    // The plan was there already, and the server keeps it as it is.
    fetchMock.mockResolvedValueOnce(answer(201, { id: 'p1', version: 'v2' })).mockResolvedValueOnce(theyHave({ notes: 'Bring wine' })).mockResolvedValueOnce(answer(200, { id: 'p1', version: 'v3' }));
    expect(await sendWaiting()).toBe(true);
    expect(sent(0)).toEqual({ to: 'POST /trips/t1/plans', body: { ...dinner, id: 'p1' } });
    expect(sent(1)).toEqual({ to: 'PUT /plans/p1', body: { ...body({ title: 'Late dinner' }), version: 'unknown' } });
    expect(sent(2).body).toEqual({ ...body({ title: 'Late dinner', notes: 'Bring wine' }), version: 'v2' });
    expect(waiting.get()).toEqual([]);
  });

  test('deleting a new plan while it is sent again deletes it', async () => {
    queue(change({ is: 'add', body: dinner, sent: dinner }, { tried: true }));
    let reply: (value: unknown) => void = () => {};
    fetchMock.mockReturnValueOnce(new Promise((done) => { reply = done; })).mockResolvedValueOnce(answer(204));
    const sending = sendWaiting();
    queue(change({ is: 'delete', body: dinner, version: null }));
    reply(answer(201, { id: 'p1', version: 'v2' }));
    await sending;
    expect(sent(1)).toEqual({ to: 'DELETE /plans/p1', body: null });
    expect(waiting.get()).toEqual([]);
  });

  test('a time zone that does not exist is said at the form, and one that waits does not break the page', async () => {
    connection.set('offline');
    await expect(save(change({ is: 'add', body: body({ start_zone: 'America/New_Yrok' }), sent: null }))).rejects.toMatchObject({ fields: { start_zone: 'Choose a time zone from the list.' } });
    expect(waiting.get()).toEqual([]);
    const wrong = body({ kind: 'flight', start_zone: 'America/New_Yrok', end_date: '2026-12-24', end_time: '20:00', end_zone: 'UTC' });
    expect(preview({ lanes: [], items: [], slots: [], only: null }, 't1', [change({ is: 'add', body: wrong, sent: null })]).items).toHaveLength(1);
  });

  test('a plan someone else deleted can be added again, and deleting it twice is fine', async () => {
    fetchMock.mockResolvedValueOnce(answer(404));
    await save(change(edit({ title: 'Late dinner' })));
    expect(waiting.get()[0]?.problem).toEqual({ is: 'gone' });
    resolve(waiting.get()[0]!, 'mine');
    expect(waiting.get()[0]).toMatchObject({ problem: null, what: { is: 'add', body: { title: 'Late dinner' } } });
    expect(waiting.get()[0]?.id).not.toBe('p1');

    dropEverything();
    fetchMock.mockResolvedValueOnce(answer(404));
    expect(await save(change({ is: 'delete', body: dinner, version: 'v1' }))).toBe(true);
  });

  test('a refusal that comes later is kept for the person, and the rest still goes', async () => {
    queue(change(edit({ title: 'Late dinner' })));
    queue(change({ is: 'comment', text: 'Hi' }, { id: 'c1' }));
    fetchMock.mockResolvedValueOnce(answer(403, { message: 'You can view this trip but not change it.' })).mockResolvedValueOnce(answer(201, { id: 7 }));
    expect(await sendWaiting()).toBe(true);
    expect(waiting.get()).toMatchObject([{ id: 'p1', problem: { is: 'refused', message: 'You can view this trip but not change it.' } }]);
  });

  test.each([401, 419, 429, 503])('after a %i everything still waits', async (status) => {
    queue(change(edit({ title: 'Late dinner' })));
    fetchMock.mockResolvedValueOnce(answer(status));
    expect(await sendWaiting()).toBe(false);
    expect(waiting.get()).toMatchObject([{ id: 'p1', problem: null }]);
  });
});

test('a trip shows what waits: added, changed and deleted plans', () => {
  const lane = { id: 'b', name: 'Benjamin', detail: '', from: { at: null, on: null }, until: { at: null, on: null }, homeward: false };
  const item = (id: string, at: string) => ({ plan: { ...dinner, id, follows: false, can_edit: true }, ride: null, version: 'v1', starts_at: at, ends_at: null });
  const data = { lanes: [lane], items: [item('p1', '2026-12-24T23:00:00Z'), item('p2', '2026-12-25T23:00:00Z')], slots: [{ plan_id: 'p2', edge: 'start', text: '', open: true, who: '', ride: null, travelers: [] }], only: null } as ItineraryData;
  const flight = body({ kind: 'flight', title: 'United 1', start_time: '08:00', start_zone: 'America/Los_Angeles', end_date: '2026-12-24', end_time: '16:25', end_zone: 'America/New_York', start_place: 'SFO', end_place: 'EWR', price_cents: 120450, currency: 'USD', travelers: ['b'] });
  const shown = preview(data, 't1', [change({ is: 'add', body: flight, sent: null }, { id: 'p3' }), change(edit({ title: 'Late dinner', end_date: '2026-12-25', end_time: '01:00', end_zone: 'America/New_York' })), change({ is: 'delete', body: dinner, version: 'v1' }, { id: 'p2' }), change({ is: 'add', body: dinner, sent: null }, { id: 'p4', trip: 't2' })]);

  expect(shown.items.map(({ plan }) => plan.title)).toEqual(['United 1', 'Late dinner']);
  expect(shown.items[0]).toMatchObject({ waiting: true, starts_at: '2026-12-24T16:00:00.000Z' });
  expect([when(shown.items[0]!), price(shown.items[0]!.plan), legOf(shown.items[0]!)?.duration]).toEqual(['8:00 AM PST to 4:25 PM EST', '1,204.50 USD', '5h 25m']);
  expect(shown.items[1]).toMatchObject({ version: 'v1' });
  expect(when(shown.items[1]!)).toBe('6:00 PM to Fri, Dec 25 1:00 AM');
  expect(shown.slots).toEqual([]);
});

test('the bar lists what waits, and asks when two people changed the same thing', () => {
  queue(change(edit({ title: 'Late dinner' })));
  queue(change({ is: 'comment', text: 'See you there' }, { id: 'c1' }));
  render(<SyncBar />);
  expect(screen.getByText('2 changes waiting to be sent')).toBeInTheDocument();
  fireEvent.click(screen.getByText(/^Undo/, { selector: 'li:last-child button' }));
  expect(screen.getByText('1 change waiting to be sent')).toBeInTheDocument();

  act(() => { dropEverything(); queue(change(edit({ start_time: '19:00' }), { problem: { is: 'clash', theirs: body({ start_time: '20:00' }), version: 'v2', parts: ['Dates and times'] } })); });
  expect(screen.getByRole('alert')).toHaveTextContent('yours is 2026-12-24 19:00, theirs is 2026-12-24 20:00');
  goOffline();
  fireEvent.click(screen.getByText('Use theirs'));
  expect(waiting.get()).toEqual([]);
  expect(since('2026-12-24T10:00:00Z', Date.parse('2026-12-24T12:00:00Z'))).toBe('2 hours ago');
});

test('a comment written offline shows as waiting, and is posted once it is sent', async () => {
  connection.set('offline');
  render(<Comments base='/trips/t1' title='Christmas' isOwner={false} emails initial={[]} />);
  fireEvent.change(screen.getByLabelText('Add a comment'), { target: { value: 'Landed!' } });
  fireEvent.click(screen.getByRole('button', { name: 'Comment' }));
  expect(await screen.findByText('Waiting to be sent')).toBeInTheDocument();
  expect(fetchMock).not.toHaveBeenCalled();

  fetchMock.mockResolvedValueOnce(answer(201, { id: 7, author: 'Mary', mine: true, body: 'Landed!', at: '2026-12-24T12:00:00Z' }));
  await act(async () => { await sendWaiting(); });
  expect(screen.queryByText('Waiting to be sent')).toBeNull();
  expect(screen.getByText('Landed!')).toBeInTheDocument();
});
