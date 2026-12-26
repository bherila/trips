import { ApiError, send } from '../api';
import { connection, keptAt } from './connection';
import { checkCopies, forgetPages, keepTrips, savedTrips, type State } from './keep';
import { sendWaiting } from './send';
import { createStore } from './store';
import { open, waiting, whoIsThis } from './waiting';

/** Goes up when this page has to show what the server says now. */
export const arrivals = createStore(0);

/** How often to look whether the connection is back, or to try again what waits. */
const AGAIN = 30_000;

let running: Promise<void> | null = null;
let again = false;
let keeping: Promise<void> | null = null;
export const synced = createStore<number | null>(null);
export const downloading = createStore<string | null>(null);
let requested: string | undefined;

export async function download(trip: string): Promise<void> {
  if (downloading.get()) return;
  downloading.set(trip);
  requested = trip;
  try {
    await sync();
    await keeping;
  } finally {
    requested = undefined;
    downloading.set(null);
  }
}

/** Sends what waits and brings this device up to date. */
export function sync(): Promise<void> {
  // Something may have been added after the running one looked.
  if (running !== null) again = true;
  else {
    running = (async () => {
      do {
        again = false;
        await run();
      } while (again);
    })().finally(() => { running = null; });
  }

  return running;
}

function tripList(value: unknown): boolean {
  return Array.isArray(value) && value.every((id: unknown) => typeof id === 'string' && id !== '');
}

async function run(): Promise<void> {
  if (!navigator.onLine) return connection.set('offline');
  let state: State;
  try {
    state = await send<State>('GET', '/offline/state', undefined, 4000);
    // Only a complete Trips answer may switch accounts or remove saved pages.
    if (typeof state?.user !== 'string' || !state.user || typeof state.csrf !== 'string' || !state.csrf
      || typeof state.build !== 'string' || !tripList(state.trips) || !tripList(state.current)) return connection.set('offline');
  } catch (problem) {
    const status = problem instanceof ApiError ? problem.status : 0;

    return connection.set(status === 401 ? 'signed-out' : 'offline');
  }
  // Someone else signed in from another tab: this page is not theirs.
  if (state.user !== whoIsThis()) {
    await forgetPages().catch(() => {});

    return window.location.reload();
  }
  document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', state.csrf);
  connection.set('online');

  const some = await alone(sendWaiting);
  if (some || keptAt.get() !== null) arrivals.set(arrivals.get() + 1);
  if (connection.get() === 'online' && !waiting.get().some(({ problem }) => !problem)) {
    const at = Date.now();
    synced.set(at);
    try {
      localStorage.setItem('trips.synced', JSON.stringify({ user: state.user, at }));
    } catch { /* A full device can still send changes and check access. */ }
  }
  const trip = requested;
  if (keeping && !trip) return;
  if (keeping) await keeping;
  keeping = keepTrips(state, trip).catch(() => {}).then(() => checkCopies(state.user)).catch(() => {
    savedTrips.set(new Set());
  }).finally(() => { keeping = null; });
}

/** In one tab at a time. Without the Web Locks API two tabs may both send, which is harmless. */
async function alone(work: () => Promise<boolean>): Promise<boolean> {
  return 'locks' in navigator ? navigator.locks.request('trips-send', work) : work();
}

/** For pages with a #sync element (trips/_sync.blade.php). */
export function start({ user = '', worker = '' }: DOMStringMap): void {
  open(user);
  try {
    const previous = JSON.parse(localStorage.getItem('trips.synced') ?? 'null') as { user: string; at: number } | null;
    if (previous?.user === user) synced.set(previous.at);
  } catch { /* Replaced after sync. */ }
  const check = () => { void checkCopies(user).catch(() => {}); };
  check();
  navigator.serviceWorker?.addEventListener('controllerchange', check);
  if (worker !== '' && 'serviceWorker' in navigator) navigator.serviceWorker.register(worker).catch(() => {});
  const look = () => { void sync(); };
  window.addEventListener('online', look);
  window.addEventListener('offline', () => connection.set('offline'));
  document.addEventListener('visibilitychange', () => { if (!document.hidden) look(); });
  setInterval(() => {
    if (!document.hidden && (connection.get() === 'offline' || waiting.get().some(({ problem }) => problem === null))) look();
  }, AGAIN);
  look();
}
