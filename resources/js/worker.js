/*
 * The service worker (docs/OFFLINE.md). It answers when the connection does not: pages come from the
 * network, or from the copy on this device if that fails or is slow. The page itself decides which
 * trips to keep (resources/js/trips/offline/keep.ts). Served as it is, from /sw.js.
 */
const PAGES = 'trips-pages';
const FILES = 'trips-files';
const OFFLINE = '/offline';
const STATE = 'trips-state';
/** How long to wait for the network when there is a copy. */
const PATIENCE = 4000;

const isKept = (path) => path === '/' || path === '/trips' || /^\/trips\/[0-9a-z]{26}$/.test(path);

self.addEventListener('install', (event) => {
  event.waitUntil(install());
});

async function install() {
  const answer = await fetch(OFFLINE, { redirect: 'error', signal: AbortSignal.timeout(15_000) });
  if (!answer.ok || !await tripsPage(answer)) throw new Error('Could not load the Trips offline page.');
  await (await caches.open(PAGES)).put(OFFLINE, answer);
  await self.skipWaiting();
}

async function tripsPage(answer) {
  return (await answer.clone().text()).includes('<meta name="trips-page" content="1">');
}

function asset(answer) {
  return answer.ok && !answer.redirected && !/html/i.test(answer.headers.get('Content-Type') ?? '');
}

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('fetch', (event) => {
  const { request } = event;
  const url = new URL(request.url);
  // Only the browser knows which part of a trip is open (PageActions.tsx): the page is the same.
  if (url.searchParams.has('part')) url.searchParams.delete('part');
  if (request.method !== 'GET' || url.origin !== self.location.origin) return;
  if (request.mode === 'navigate') event.respondWith(page(event, url));
  // Built files have their content in their name, so a copy is never out of date.
  else if (url.pathname.startsWith('/build/assets/')) event.respondWith(file(request));
});

async function file(request) {
  const cache = await caches.open(FILES);
  const kept = await cache.match(request.url);
  if (kept && asset(kept)) return kept;
  const answer = await fetch(request);
  if (!asset(answer)) return Response.error();
  await cache.put(request.url, answer.clone());

  return answer;
}

// Check the body inside the four-second race. A portal can send 200 and then stall.
async function navigate(request, path) {
  if (!isKept(path)) return fetch(request);
  const answer = await fetch(request, { signal: AbortSignal.timeout(15_000) });
  if (answer.status >= 500 || [408, 429].includes(answer.status)) return null;
  if (answer.ok && !await tripsPage(answer)) return null;

  return answer;
}

async function page(event, url) {
  const asked = generation();
  const network = navigate(event.request, url.pathname).catch(() => null);
  const path = url.pathname === '/' ? '/trips' : url.pathname;
  const kept = isKept(url.pathname) ? await copy(path, url.search) : undefined;
  if (kept === undefined) {
    const answer = await network;
    if (answer !== null) {
      event.waitUntil(keep(answer.clone(), url, asked));
      return answer;
    }

    return (await caches.match(OFFLINE)) ?? Response.error();
  }
  // The answer is kept for next time even when it comes too late for this one.
  event.waitUntil(network.then((answer) => answer !== null && keep(answer.clone(), url, asked)));
  const answer = await Promise.race([network, new Promise((resolve) => { setTimeout(resolve, PATIENCE, null); })]);

  return answer ?? marked(kept);
}

/** The copy of a page. One traveler's plans can also be shown from the copy of the whole trip. */
async function copy(path, search) {
  const cache = await caches.open(PAGES);

  return (await cache.match(path + search)) ?? cache.match(path);
}

/** Changes when the saved pages are deleted (keep.ts). */
async function generation() {
  const kept = await (await caches.open(STATE)).match('/generation');

  return kept === undefined ? '' : kept.text();
}

async function keep(answer, url, asked) {
  if (!isKept(url.pathname) || url.pathname === '/') return;
  const cache = await caches.open(PAGES);
  // The trip is gone, or no longer shared with this person.
  if (answer.status === 403 || answer.status === 404) await cache.delete(url.pathname, { ignoreSearch: true });
  if (!answer.ok || answer.redirected) return;
  const headers = new Headers(answer.headers);
  headers.set('X-Kept-At', new Date().toISOString());
  await cache.put(url.pathname + url.search, new Response(await answer.blob(), { status: 200, headers }));
  // Someone signed out while this was on its way.
  if (await generation() !== await asked) await cache.delete(url.pathname + url.search);
}

/** Tells the page that it is a copy, and from when. Its security policy comes with it. */
async function marked(kept) {
  const headers = new Headers(kept.headers);
  headers.delete('Content-Encoding');
  headers.delete('Content-Length');
  const html = await kept.text();

  return new Response(html.replace('<html ', `<html data-kept-at="${headers.get('X-Kept-At') ?? ''}" `), { status: 200, headers });
}
