import { checkCopies, forgetPages, generation, keepPage, keepTrips, savedTrips, type State } from '@/trips/offline/keep';

/** Which pages are on the device, and when they are shown. Browsers have the real Cache; this has its rules. */

const HERE = 'http://localhost';
const [ONE, TWO, OLD] = ['01aaaaaaaaaaaaaaaaaaaaaaaa', '01bbbbbbbbbbbbbbbbbbbbbbbb', '01cccccccccccccccccccccccc'];

class FakeResponse {
  readonly headers: Map<string, string> & { get: (name: string) => string | undefined };

  readonly status: number;

  redirected = false;

  constructor(readonly body: string, { status = 200, headers = new Map() }: { status?: number; headers?: Map<string, string> } = {}) {
    this.status = status;
    this.headers = headers as FakeResponse['headers'];
  }

  get ok() { return this.status >= 200 && this.status < 300; }

  clone() { return new FakeResponse(this.body, this); }

  text = async () => this.body;

  blob = async () => this.body;

  json = async () => JSON.parse(this.body) as unknown;

  static error() { return new FakeResponse('', { status: 0 }); }
}

class FakeCache {
  readonly entries = new Map<string, FakeResponse>();

  private key = (url: string | { url: string }) => new URL(typeof url === 'string' ? url : url.url, HERE).href;

  match = async (url: string) => this.entries.get(this.key(url))?.clone();

  put = async (url: string, answer: FakeResponse) => { this.entries.set(this.key(url), answer); };

  add = async (url: string) => { this.entries.set(this.key(url), await (fetch as unknown as (url: string) => Promise<FakeResponse>)(url)); };

  keys = async () => [...this.entries.keys()].map((url) => ({ url }));

  delete = async (url: string, { ignoreSearch = false } = {}) => {
    for (const key of this.entries.keys()) if (key === this.key(url) || (ignoreSearch && key.split('?')[0] === this.key(url))) this.entries.delete(key);

    return true;
  };
}

let stores: Map<string, FakeCache>;
const pages = () => [...(stores.get('trips-pages')?.entries.keys() ?? [])].map((url) => url.slice(HERE.length)).toSorted();
const fetchMock = jest.fn();
const page = (url: string) => `<html lang="en"><meta name="trips-page" content="1">${url}`;
const portal = () => new FakeResponse('<html>Buy Wi-Fi</html>', { headers: new Map([['Content-Type', 'text/html']]) });
const site = (answers: Record<string, FakeResponse | Error> = {}) => fetchMock.mockImplementation(async (request: string | { url: string }) => {
  const url = (typeof request === 'string' ? request : request.url).replace(HERE, '');
  const answer = answers[url] ?? new FakeResponse(url === '/build/manifest.json' ? JSON.stringify({ a: { file: 'assets/a-1.js', css: ['assets/a-1.css'] } }) : url.startsWith('/build/') ? url : page(url));
  if (answer instanceof Error) throw answer;

  return answer.clone();
});
const down = () => fetchMock.mockRejectedValue(new TypeError('Failed to fetch'));

beforeEach(() => {
  stores = new Map();
  const caches = {
    open: async (name: string) => stores.get(name) ?? stores.set(name, new FakeCache()).get(name),
    match: async (url: string) => stores.get('trips-pages')?.match(url),
  };
  Object.assign(globalThis.crypto, { randomUUID: () => String(Math.random()) });
  Object.assign(globalThis, { caches, fetch: fetchMock, Response: FakeResponse, Headers: Map });
  fetchMock.mockReset();
  localStorage.clear();
  site();
});

const state = (more: Partial<State> = {}): State => ({ user: '1', csrf: 'x', build: 'b1', trips: [ONE, TWO, OLD], current: [ONE, TWO], ...more });

describe('what is kept', () => {
  test('the list, the current trips and what they need, and past trips once they were opened', async () => {
    await keepTrips(state());
    expect(pages()).toEqual(['/offline', '/trips', `/trips/${ONE}`, `/trips/${TWO}`]);
    expect([...stores.get('trips-files')!.entries.keys()]).toEqual([`${HERE}/build/assets/a-1.js`, `${HERE}/build/assets/a-1.css`]);

    await stores.get('trips-pages')!.put(`/trips/${OLD}`, new FakeResponse('old'));
    await keepTrips(state({ build: 'b2' }));
    expect(pages()).toContain(`/trips/${OLD}`);
  });

  test('manual download includes a past trip, and losing an asset disables readiness until repaired', async () => {
    Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { controller: {} } });
    await keepTrips(state());
    await checkCopies('1');
    expect(savedTrips.get().has(OLD)).toBe(false);
    await keepTrips(state(), OLD);
    await checkCopies('1');
    expect(savedTrips.get().has(OLD)).toBe(true);
    await checkCopies('2');
    expect(savedTrips.get().size).toBe(0);
    await stores.get('trips-files')!.delete('/build/assets/a-1.js');
    await checkCopies('1');
    expect(savedTrips.get().size).toBe(0);
    await keepTrips(state());
    await checkCopies('1');
    expect(savedTrips.get().has(OLD)).toBe(true);
    Reflect.deleteProperty(navigator, 'serviceWorker');
  });

  test('private documents leave the device with the account or access to the trip', async () => {
    await keepTrips(state());
    const cache = stores.get('trips-documents')!;
    await cache.put(`/documents/1/${ONE}/id/a.pdf`, new FakeResponse('one'));
    await cache.put(`/documents/1/${TWO}/id/b.pdf`, new FakeResponse('two'));
    await keepTrips(state({ trips: [ONE], current: [ONE] }));
    expect(cache.entries.size).toBe(1);
    await forgetPages();
    expect(cache.entries.size).toBe(0);
  });

  test('a trip that is no longer theirs goes at once', async () => {
    await keepTrips(state());
    await keepTrips(state({ trips: [ONE], current: [ONE] }));
    expect(pages()).toEqual(['/offline', '/trips', `/trips/${ONE}`]);
  });

  test('pages are not fetched again and again, except after a release', async () => {
    await keepTrips(state());
    fetchMock.mockClear();
    await keepTrips(state());
    expect(fetchMock).not.toHaveBeenCalled();
    site({ '/build/manifest.json': new FakeResponse(JSON.stringify({ a: { file: 'assets/a-2.js' } })) });
    await keepTrips(state({ build: 'b2' }));
    expect([...stores.get('trips-files')!.entries.keys()]).toEqual([`${HERE}/build/assets/a-2.js`]);
  });

  test('the files of the pages that are kept stay when a page could not be fetched', async () => {
    await keepTrips(state());
    site({ '/build/manifest.json': new FakeResponse(JSON.stringify({ a: { file: 'assets/a-2.js' } })), [`/trips/${ONE}`]: new Error('gone') });
    await keepTrips(state({ build: 'b2' }));
    expect(stores.get('trips-files')!.entries.has(`${HERE}/build/assets/a-1.js`)).toBe(true);
  });

  test('a built file that could not be fetched is tried again the next time', async () => {
    site({ '/build/assets/a-1.js': new Error('gone') });
    await keepTrips(state());
    expect(stores.get('trips-files')!.entries.has(`${HERE}/build/assets/a-1.js`)).toBe(false);
    site();
    await keepTrips(state());
    expect(stores.get('trips-files')!.entries.has(`${HERE}/build/assets/a-1.js`)).toBe(true);
  });

  test('a portal cannot replace saved pages or files during a release', async () => {
    await keepTrips(state());
    site({ '/build/manifest.json': new FakeResponse(JSON.stringify({ a: { file: 'assets/a-2.js' } })), '/build/assets/a-2.js': portal(), '/trips': portal() });
    await keepTrips(state({ build: 'b2' }));
    expect(stores.get('trips-pages')!.entries.get(HERE + '/trips')?.body).toBe(page('/trips'));
    expect([...stores.get('trips-files')!.entries.keys()]).toEqual([`${HERE}/build/assets/a-1.js`, `${HERE}/build/assets/a-1.css`]);
    expect(localStorage.getItem('trips.kept')).toContain('b1');
  });

  test('a past trip that was only opened for one traveler is kept whole at once', async () => {
    await keepTrips(state());
    await stores.get('trips-pages')!.put(`/trips/${OLD}?traveler=x`, new FakeResponse('one'));
    await keepTrips(state());
    expect(pages()).toEqual(['/offline', '/trips', `/trips/${ONE}`, `/trips/${TWO}`, `/trips/${OLD}`]);
  });

  test('pages over the limit go, because their files will', async () => {
    const many = Array.from({ length: 45 }, (_, i) => `01${String(i).padStart(24, '0')}`);
    await keepTrips(state());
    for (const trip of many) await stores.get('trips-pages')!.put(`/trips/${trip}`, new FakeResponse('old'));
    await keepTrips(state({ build: 'b2', trips: many, current: [] }));
    expect(pages().filter((url) => url.startsWith('/trips/'))).toHaveLength(40);
  });

  test('a page that another tab asked for before the pages were deleted is not kept', async () => {
    const asked = await generation();
    await forgetPages();
    await keepPage(`/trips/${ONE}`, new FakeResponse('late') as unknown as Response, asked);
    expect(pages()).toEqual([]);
    await keepPage(`/trips/${ONE}`, new FakeResponse('new') as unknown as Response, await generation());
    expect(pages()).toEqual([`/trips/${ONE}`]);
  });

  test('someone else on this device starts with nothing', async () => {
    await keepTrips(state());
    await keepTrips(state({ user: '2', trips: [], current: [] }));
    expect(pages()).toEqual(['/offline', '/trips']);
  });
});

describe('the service worker', () => {
  type Handler = (event: unknown) => void;
  const handlers: Record<string, Handler> = {};

  /** Opens a page as the browser does, and waits for what the worker does after answering. */
  async function visit(path: string): Promise<{ body: string; status: number }> {
    let answer: Promise<FakeResponse> | undefined;
    const later: Promise<unknown>[] = [];
    handlers.fetch?.({ request: { url: HERE + path, method: 'GET', mode: 'navigate' }, respondWith: (value: Promise<FakeResponse>) => { answer = value; }, waitUntil: (work: Promise<unknown>) => { later.push(work); } });
    const { body, status } = (await answer)!;
    for (let i = 0; i < later.length; i++) await later[i];

    return { body, status };
  }

  beforeEach(async () => {
    // The worker is not built, so this is the file as it is served. Here `self` is the window.
    const listen = jest.spyOn(window, 'addEventListener').mockImplementation((name: string, handler: unknown) => { handlers[name] = handler as Handler; });
    jest.isolateModules(() => { jest.requireActual('../../resources/js/worker.js'); });
    listen.mockRestore();
    await keepTrips(state());
  });

  test('with a connection it shows what the server says, and keeps it', async () => {
    site({ [`/trips/${ONE}`]: new FakeResponse(page('new')) });
    expect((await visit(`/trips/${ONE}`)).body).toBe(page('new'));
    down();
    expect((await visit(`/trips/${ONE}`)).body).toMatch(/^<html data-kept-at="20[^"]+" lang="en"><meta name="trips-page" content="1">new$/);
  });

  test('without one it shows the copy, also of the start page and for one traveler, or says that there is none', async () => {
    down();
    expect((await visit('/')).body).toContain('/trips');
    expect((await visit(`/trips/${ONE}?traveler=x`)).body).toContain(`/trips/${ONE}`);
    // Every part of a trip is in its page, so opening one keeps no second copy that could be older.
    expect((await visit(`/trips/${ONE}?part=x`)).body).toContain(`/trips/${ONE}`);
    expect(pages().filter((page) => page.includes('part='))).toEqual([]);
    expect((await visit(`/trips/${OLD}`)).body).toContain('/offline');
    expect((await visit('/settings')).body).toContain('/offline');
  });

  test('when the server is broken it shows the copy, and what the server refuses is not kept', async () => {
    site({ [`/trips/${ONE}`]: new FakeResponse('broken', { status: 503 }), [`/trips/${TWO}`]: new FakeResponse('not yours', { status: 404 }) });
    expect((await visit(`/trips/${ONE}`)).body).toContain('data-kept-at');
    expect(await visit(`/trips/${TWO}`)).toEqual({ body: 'not yours', status: 404 });
    expect(pages()).not.toContain(`/trips/${TWO}`);
  });

  test('a Wi-Fi sign-in page cannot replace a trip or the offline page', async () => {
    site({ '/': portal(), '/offline': portal(), [`/trips/${ONE}`]: portal(), [`/trips/${OLD}`]: portal() });
    expect((await visit('/')).body).toContain('data-kept-at');
    expect((await visit(`/trips/${ONE}`)).body).toContain('data-kept-at');
    expect((await visit(`/trips/${OLD}`)).body).toContain('/offline');
    let install: Promise<unknown> | undefined;
    handlers.install?.({ waitUntil: (work: Promise<unknown>) => { install = work; } });
    await expect(install).rejects.toThrow('offline page');
    down();
    expect((await visit(`/trips/${ONE}`)).body).toContain(ONE);
    expect((await visit(`/trips/${OLD}`)).body).toContain('/offline');
  });

  test('an HTML response is never saved as JavaScript', async () => {
    const url = '/build/assets/b-2.js';
    site({ [url]: portal() });
    let answer: Promise<FakeResponse> | undefined;
    handlers.fetch?.({ request: { url: HERE + url, method: 'GET', mode: 'cors' }, respondWith: (value: Promise<FakeResponse>) => { answer = value; } });
    expect((await answer)?.status).toBe(0);
    expect(stores.get('trips-files')!.entries.has(HERE + url)).toBe(false);
  });

  test('on a slow connection it shows the copy after a few seconds, and keeps the answer for next time', async () => {
    let reply: (value: FakeResponse) => void = () => {};
    fetchMock.mockReturnValue(new Promise((done) => { reply = done; }));
    jest.useFakeTimers();
    const opened = visit(`/trips/${ONE}`);
    await jest.advanceTimersByTimeAsync(4000);
    jest.useRealTimers();
    reply(new FakeResponse(page('late')));
    expect((await opened).body).toContain('data-kept-at');
    expect(stores.get('trips-pages')!.entries.get(`${HERE}/trips/${ONE}`)?.body).toBe(page('late'));
  });

  test('an answer that comes after someone signed out is not kept', async () => {
    let reply: (value: FakeResponse) => void = () => {};
    fetchMock.mockReturnValue(new Promise((done) => { reply = done; }));
    jest.useFakeTimers();
    const opened = visit(`/trips/${ONE}`);
    await jest.advanceTimersByTimeAsync(4000);
    jest.useRealTimers();
    await forgetPages();
    reply(new FakeResponse(page('late')));
    await opened;
    expect(pages()).toEqual(['/offline']);
  });

  test('it leaves everything else alone', () => {
    const respondWith = jest.fn();
    for (const [url, method, mode] of [[`${HERE}/offline/state`, 'GET', 'cors'], [`${HERE}/trips`, 'POST', 'navigate'], ['https://elsewhere.example.test/', 'GET', 'navigate']]) handlers.fetch?.({ request: { url, method, mode }, respondWith });
    expect(respondWith).not.toHaveBeenCalled();
  });
});

// Last, because nothing is kept after it until the next page.
test('signing out leaves nothing, not even a page that was on its way', async () => {
  await keepTrips(state());
  await forgetPages(true);
  expect(pages()).toEqual(['/offline']);
  await keepTrips(state());
  expect(pages()).toEqual(['/offline']);
});
