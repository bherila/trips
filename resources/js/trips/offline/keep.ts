/**
 * Keeps pages on this device for when there is no connection (docs/OFFLINE.md). The service worker
 * shows them; this decides which there are. Nothing here is needed while online, so it never gets in
 * the way: without the Cache API, or when a page cannot be fetched, it does nothing.
 */

import { pruneDocuments } from './documents';
import { createStore } from './store';

const PAGES = 'trips-pages';
const FILES = 'trips-files';
const OFFLINE = '/offline';
const LAST = 'trips.kept';

/** The pages that work without a connection (worker.js has the same list). */
const KEPT = /^\/(offline|trips(\/[0-9a-z]{26})?)$/;

/** Fetching every page again costs the server a little, so not on every page view. */
const FRESH = 10 * 60_000;

/** Most trips on one device: the current ones, then others that were opened on it. */
const MOST = 40;

/** What the server says about this person (OfflineController::state). */
export interface State { user: string; csrf: string; build: string; trips: string[]; current: string[] }

interface Last { user: string; build: string; at: number; files: string[]; pinned: string[] }

export const savedTrips = createStore<ReadonlySet<string>>(new Set());

/** A timestamp alone cannot tell us if the browser has reclaimed a page or a script. */
export async function checkCopies(user: string): Promise<void> {
  const info = last();
  const ready = new Set<string>();
  if (info?.user === user && info.files?.length && 'caches' in window && navigator.serviceWorker?.controller) {
    const files = await caches.open(FILES);
    const built = new Set((await files.keys()).map(({ url }) => new URL(url).pathname));
    const pages = await caches.open(PAGES);
    if (info.files.every((file) => built.has(file)) && await pages.match('/trips') && await pages.match(OFFLINE)) {
      for (const { url } of await pages.keys()) {
        const trip = /^\/trips\/([0-9a-z]{26})$/.exec(new URL(url).pathname + new URL(url).search)?.[1];
        if (trip) ready.add(trip);
      }
    }
  }
  savedTrips.set(ready);
}

function last(): Last | null {
  try {
    return JSON.parse(localStorage.getItem(LAST) ?? 'null') as Last | null;
  } catch {
    return null;
  }
}

/** Set when someone signs out, so that a page still on its way is not kept. */
let stopped = false;

const STATE = 'trips-state';
const GENERATION = '/generation';

/**
 * Changes whenever the saved pages are deleted. Whoever saves a page (here, live.ts and worker.js)
 * reads it before asking the server, because an answer that was asked for before someone signed out
 * may arrive after it, also in another tab.
 */
export async function generation(): Promise<string> {
  if (!('caches' in window)) return '';
  const cache = await caches.open(STATE);

  return await (await cache.match(GENERATION))?.text() ?? '';
}

/** `asked` is the generation from before the page was asked for. */
export async function keepPage(url: string, answer: Response, asked: string): Promise<void> {
  if (stopped || !('caches' in window) || !KEPT.test(new URL(url, window.location.href).pathname)) return;
  const headers = new Headers(answer.headers);
  headers.set('X-Kept-At', new Date().toISOString());
  const cache = await caches.open(PAGES);
  await cache.put(url, new Response(await answer.blob(), { status: 200, headers }));
  // Looked at afterwards: a page saved before the generation changed is deleted with the others.
  if (await generation() !== asked) await cache.delete(url);
}

async function fetchPage(url: string): Promise<boolean> {
  try {
    const asked = await generation();
    const answer = await fetch(url, { credentials: 'same-origin', redirect: 'error', signal: AbortSignal.timeout(15_000), headers: { Accept: 'text/html' } });
    if (!answer.ok || answer.redirected || !(await answer.clone().text()).includes('<meta name="trips-page" content="1">')) return false;
    await keepPage(url, answer, asked);

    return true;
  } catch {
    return false;
  }
}

/** Every built file: a saved page may need one that this page did not. */
async function builtFiles(): Promise<string[] | null> {
  try {
    const answer = await fetch('/build/manifest.json', { redirect: 'error', signal: AbortSignal.timeout(15_000) });
    if (!answer.ok) return null;
    const chunks = Object.values(await answer.json() as Record<string, { file: string; css?: string[]; assets?: string[] }>);

    if (chunks.length === 0 || chunks.some(({ file }) => typeof file !== 'string')) return null;

    return [...new Set(chunks.flatMap(({ file, css = [], assets = [] }) => [file, ...css, ...assets]))].map((file) => `/build/${file}`);
  } catch {
    return null;
  }
}

/** Fetches what this person needs offline, and deletes what is no longer theirs. */
export async function keepTrips(state: State, requested?: string): Promise<void> {
  if (stopped || !('caches' in window)) return;
  const before = last();
  // Someone else was signed in here: their pages go first.
  if (before !== null && before.user !== state.user) await forgetPages();

  const asked = await generation();
  const pages = await caches.open(PAGES);
  let kept = (await pages.keys()).map(({ url }) => new URL(url));
  const tripOf = ({ pathname }: URL) => /^\/trips\/([^/]+)$/.exec(pathname)?.[1] ?? null;
  const theirs = new Set(state.trips);
  await pruneDocuments(state.user, theirs);
  for (const url of kept) {
    const trip = tripOf(url);
    // One traveler's plans are also in the page of the whole trip.
    if (trip !== null && (!theirs.has(trip) || url.search !== '')) await pages.delete(url.href);
  }

  const opened = kept.map(tripOf).filter((trip) => trip !== null && theirs.has(trip)) as string[];
  const prior = before?.user === state.user ? before.pinned ?? [] : [];
  const pinned = [...new Set([...(requested ? [requested] : []), ...prior])].filter((id) => theirs.has(id)).slice(0, MOST);
  const trips = [...new Set([...pinned, ...state.current, ...opened])].slice(0, MOST);
  const wanted = [OFFLINE, '/trips', ...trips.map((trip) => `/trips/${trip}`)];
  // A page over the limit is not refreshed, so after a release its files would be gone.
  for (const url of kept) if (!wanted.includes(url.pathname)) await pages.delete(url.href);
  // Without the pages just deleted: a trip that was only there for one traveler still has to be fetched.
  kept = (await pages.keys()).map(({ url }) => new URL(url));
  const have = new Set(kept.map(({ pathname }) => pathname));
  const files = await caches.open(FILES);
  const there = new Set((await files.keys()).map(({ url }) => new URL(url).pathname));
  const everything = !before?.files?.length || before.files.some((file) => !there.has(file)) || before.user !== state.user || before.build !== state.build || Date.now() - before.at > FRESH;
  const built = everything ? await builtFiles() : null;
  let complete = true;
  if (built !== null) {
    // Before the pages that need them.
    await Promise.all(built.filter((file) => !there.has(file)).map(async (file) => {
      try {
        const answer = await fetch(file, { redirect: 'error', signal: AbortSignal.timeout(15_000) });
        if (!answer.ok || answer.redirected || /html/i.test(answer.headers.get('Content-Type') ?? '')) complete = false;
        else await files.put(file, answer);
      } catch {
        complete = false;
      }
    }));
  }
  if (everything && (!complete || !built)) return;
  for (const url of wanted) {
    if (stopped || await generation() !== asked) return;
    if (everything || !have.has(url) || url === `/trips/${requested}`) complete = await fetchPage(url) && complete;
  }
  if (!complete || stopped || await generation() !== asked) return;
  if (!everything || built === null) {
    if (requested && before) localStorage.setItem(LAST, JSON.stringify({ ...before, pinned }));
    return;
  }

  // No page needs the files of an earlier version any more.
  const current = new Set(built);
  for (const { url } of await files.keys()) if (!current.has(new URL(url).pathname)) await files.delete(url);
  if (!stopped && await generation() === asked) {
    localStorage.setItem(LAST, JSON.stringify({ user: state.user, build: state.build, at: Date.now(), pinned, files: built } satisfies Last));
  }
}

/** Deletes the saved pages of whoever was signed in. The files are the same for everyone. */
export async function forgetPages(forGood = false): Promise<void> {
  stopped ||= forGood;
  localStorage.removeItem(LAST);
  localStorage.removeItem('trips.synced');
  savedTrips.set(new Set());
  if (!('caches' in window)) return;
  await (await caches.open(STATE)).put(GENERATION, new Response(crypto.randomUUID()));
  await pruneDocuments();
  const pages = await caches.open(PAGES);
  for (const { url } of await pages.keys()) if (new URL(url).pathname !== OFFLINE) await pages.delete(url);
}
