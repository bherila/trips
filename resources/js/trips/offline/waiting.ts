import type { Comment } from '../types';
import { combine, type Part, type PlanBody, sameBody } from './changes';
import { createStore } from './store';

/**
 * What waits on this device to be sent: changed plans and comments. It is in localStorage, by person,
 * until the server has accepted it or the person drops it.
 */

export type Problem =
  /** Someone else changed the same parts. */
  | { is: 'clash'; theirs: PlanBody; version: string; parts: Part[] }
  /** The plan was deleted meanwhile. */
  | { is: 'gone' }
  | { is: 'refused'; message: string };

export type What =
  /** `sent` is what the first try sent. If it arrived, that is what the server has. */
  | { is: 'add'; body: PlanBody; sent: PlanBody | null }
  /** `sent` is what an earlier try may have saved without an answer reaching us. */
  | { is: 'edit'; before: PlanBody; body: PlanBody; version: string | null; sent: PlanBody | null }
  /** Without a version it is deleted whatever it says, and it is fine if it is not there. */
  | { is: 'delete'; body: PlanBody; version: string | null }
  | { is: 'comment'; text: string };

export interface Change {
  /** The new plan or comment, or the plan that changes. */
  id: string;
  trip: string;
  tripTitle: string;
  /** The trip's travelers, to say who a plan is for when there is no page to ask. */
  names: Record<string, string>;
  at: string;
  /** Goes up when someone changes it again, which may be while it is being sent. */
  rev: number;
  /** Whether it was sent without an answer, so it may have arrived. */
  tried: boolean;
  problem: Problem | null;
  what: What;
}

const KEY = 'trips.waiting.';

/** A version that no plan has. The server answers with the plan as it is, so that nothing is overwritten unseen. */
export const UNKNOWN = 'unknown';
const NONE: Change[] = [];

let user = '';
export const waiting = createStore<Change[]>(NONE);

function read(): Change[] {
  try {
    const kept = JSON.parse(localStorage.getItem(KEY + user) ?? '[]') as Change[];

    return kept.length === 0 ? NONE : kept;
  } catch {
    return NONE;
  }
}

/** Every write starts from what is stored, because another tab may have changed it. */
function change(next: (now: Change[]) => Change[]): void {
  const changes = next(read());
  if (changes.length === 0) localStorage.removeItem(KEY + user);
  else localStorage.setItem(KEY + user, JSON.stringify(changes));
  waiting.set(changes.length === 0 ? NONE : changes);
}

export function whoIsThis(): string {
  return user;
}

export function open(id: string): void {
  user = id;
  waiting.set(read());
}

window.addEventListener('storage', ({ key }) => {
  if (key === null || key === KEY + user) waiting.set(read());
});

/** A sign-out confirmation covers only the changes present when the person agreed. */
export function pendingCopies(): Map<string, string | null> {
  return new Map(Object.keys(localStorage).filter((key) => key.startsWith(KEY)).map((key) => [key, localStorage.getItem(key)]));
}

/** How much waits on this device, whoever made it. */
export function countAll(): number {
  return [...pendingCopies().values()].reduce((sum, value) => sum + (JSON.parse(value ?? '[]') as Change[]).length, 0);
}

/** A change made in another tab while signing out still belongs to that person. */
export function dropEverything(confirmed = pendingCopies()): void {
  for (const [key, value] of confirmed) if (localStorage.getItem(key) === value) localStorage.removeItem(key);
  waiting.set(read());
}

const ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

/** A ULID: a time and 80 random bits, in the letters the server uses for its own. */
export function newId(): string {
  let time = Date.now();
  let id = '';
  for (let i = 0; i < 10; i++) {
    id = ALPHABET.charAt(time % 32) + id;
    time = Math.floor(time / 32);
  }

  return id + [...crypto.getRandomValues(new Uint8Array(16))].map((byte) => ALPHABET.charAt(byte % 32)).join('');
}

/** Two changes to one plan are one change. Null when together they change nothing. */
function together(old: Change, next: Change): Change | null {
  const now = { ...next, at: old.at, rev: old.rev + 1, tried: old.tried };
  const [from, to] = [old.what, next.what];
  if (from.is === 'add') {
    if (to.is === 'edit') return { ...now, what: { ...from, body: { ...to.body, ...(from.body.decides === undefined ? {} : { decides: from.body.decides }) } } };
    // It may be on the server already, so it has to be deleted there too.
    if (to.is === 'delete') return old.tried ? { ...now, what: { ...to, version: null } } : null;
  }
  if (from.is === 'edit') {
    if (to.is === 'edit') return sameBody(from.before, to.body) && !old.tried ? null : { ...now, what: { ...from, body: to.body } };
    if (to.is === 'delete') return { ...now, what: { ...to, version: old.tried ? null : from.version } };
  }

  return now;
}

/** Keep a change until it can be sent. */
export function queue(next: Change): void {
  change((now) => {
    const old = now.find(({ id }) => id === next.id);
    if (old === undefined) return [...now, next];
    const both = together(old, next);

    return now.flatMap((one) => (one !== old ? [one] : both === null ? [] : [both]));
  });
}

export function drop(id: string): void {
  change((now) => now.filter((one) => one.id !== id));
}

export function update(id: string, next: (one: Change) => Change): void {
  change((now) => now.map((one) => (one.id === id ? next(one) : one)));
}

/**
 * The server has it. If the person changed it again while it was on its way, what is left is the
 * difference with `body`, which is what the plan says there now.
 */
export function arrived(sent: Change, version: string | null, body: PlanBody | null): void {
  change((now) => now.flatMap((one) => {
    if (one.id !== sent.id) return [one];
    // The first try of a new plan may have had less in it than there is now.
    const all = sent.what.is !== 'add' || body === null || sameBody(body, sent.what.body);
    if ((one.rev === sent.rev && all) || body === null) return [];
    if (one.what.is === 'delete') return [{ ...one, tried: false, what: { ...one.what, version: version === UNKNOWN ? null : version } }];
    if (one.what.is === 'comment' || sent.what.is === 'comment') return [];
    // Only what they changed since then, on top of what is there now.
    const mine = combine(sent.what.is === 'add' ? body : sent.what.body, one.what.body, body).body;

    return sameBody(mine, body) ? [] : [{ ...one, tried: false, what: { is: 'edit', before: body, body: mine, version, sent: null } }];
  }));
}

type Posted = (trip: string, comment: Comment) => void;
const listeners = new Set<Posted>();

/** Hear about comments that were posted after waiting. */
export function onPosted(listener: Posted): () => void {
  listeners.add(listener);

  return () => { listeners.delete(listener); };
}

export function posted(trip: string, comment: Comment): void {
  for (const listener of listeners) listener(trip, comment);
}
