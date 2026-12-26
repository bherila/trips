import { ApiError, noAnswer, send } from '../api';
import type { Comment, Plan } from '../types';
import { combine, type PlanBody, sameBody, take, tidy } from './changes';
import { connection } from './connection';
import { arrived, type Change, drop, newId, posted, type Problem, queue, UNKNOWN, update, waiting, type What } from './waiting';

/** Longer than this and we do not know whether it arrived. It is safe to send again. */
const PATIENCE = 20_000;

/** What the server answers when a plan is no longer what the person changed (PlanController::changed). */
interface Changed { plan: Plan; version: string }

/** `body` is what the plan says now, which may have parts from someone else. */
type Outcome = { is: 'done'; version: string | null; body: PlanBody | null } | { is: 'problem'; problem: Problem };

const changedNow = (problem: unknown): Changed | null => (problem instanceof ApiError && problem.status === 409 ? problem.data as Changed : null);

/** No answer, or one that says nothing about the change itself: it can still arrive later. */
export const tryLater = (problem: unknown) => problem instanceof ApiError && (problem.status === 0 || problem.status === 401 || problem.status === 419 || problem.status === 429 || problem.status >= 500);

const withSent = (what: What): What => (what.is === 'add' || what.is === 'edit' ? { ...what, sent: what.sent ?? what.body } : what);

function isZone(zone: string): boolean {
  try {
    return Intl.DateTimeFormat('en-US', { timeZone: zone }) !== null;
  } catch {
    return false;
  }
}

/** Queues it, unless the form can say now what the server would refuse later. */
function keepForLater(change: Change): void {
  const { what } = change;
  if (what.is === 'add' || what.is === 'edit') {
    for (const field of ['start_zone', 'end_zone'] as const) {
      const zone = what.body[field];
      if (zone !== null && !isZone(zone)) throw new ApiError('Choose a time zone from the list.', 422, { [field]: 'Choose a time zone from the list.' });
    }
  }
  queue(change);
}

function lost(problem: unknown): void {
  if (!(problem instanceof ApiError)) return;
  if (problem.status === 0) connection.set('offline');
  if (problem.status === 401) connection.set('signed-out');
}

export async function postComment(base: string, body: string, id: string): Promise<Comment> {
  const saved = await send<Comment>('POST', `${base}/comments`, { body, id }, PATIENCE);
  if (typeof saved?.id !== 'number') throw noAnswer();

  return saved;
}

/** Sends one change. Throws the server's refusal, except when someone else's change is the reason. */
async function deliver({ id, trip, what }: Change): Promise<Outcome> {
  if (what.is === 'add') {
    // The same as the first time: the server keeps what it has. Later edits follow as a change to it.
    const body = what.sent ?? what.body;
    const saved = await send<{ version: string }>('POST', `/trips/${trip}/plans`, { ...body, id }, PATIENCE);
    if (!saved?.version) throw noAnswer();

    // If it was there already, someone else may have changed it since.
    return { is: 'done', version: what.sent === null ? saved.version : UNKNOWN, body };
  }
  if (what.is === 'comment') {
    posted(trip, await postComment(`/trips/${trip}`, what.text, id));

    return { is: 'done', version: null, body: null };
  }
  if (what.is === 'delete') {
    try {
      const answer = await send('DELETE', `/plans/${id}`, what.version === null ? undefined : { version: what.version }, PATIENCE);
      if (answer !== null) throw noAnswer();
    } catch (problem) {
      const now = changedNow(problem);
      if (now !== null) return { is: 'problem', problem: { is: 'clash', theirs: tidy(now.plan), version: now.version, parts: [] } };
      // Someone else deleted it first.
      if (!(problem instanceof ApiError && problem.status === 404)) throw problem;
    }

    return { is: 'done', version: null, body: null };
  }

  let { body, version } = what;
  // Someone may change it again while the two are being put together.
  for (let i = 0; ; i++) {
    try {
      const saved = await send<{ version: string }>('PUT', `/plans/${id}`, { ...body, ...(version === null ? {} : { version }) }, PATIENCE);
      if (!saved?.version) throw noAnswer();

      return { is: 'done', version: saved.version, body };
    } catch (problem) {
      if (problem instanceof ApiError && problem.status === 404) return { is: 'problem', problem: { is: 'gone' } };
      const now = changedNow(problem);
      if (now === null || i === 3) throw problem;
      const theirs = tidy(now.plan);
      // An earlier try did arrive: what is there is our own change.
      const before = what.sent !== null && sameBody(what.sent, theirs) ? theirs : what.before;
      const both = combine(before, what.body, theirs);
      if (both.clashes.length > 0) return { is: 'problem', problem: { is: 'clash', theirs, version: now.version, parts: both.clashes } };
      if (sameBody(both.body, theirs)) return { is: 'done', version: now.version, body: theirs };
      ({ body } = both);
      ({ version } = now);
    }
  }
}

function settle(change: Change, outcome: Outcome): void {
  if (outcome.is === 'done') arrived(change, outcome.version, outcome.body);
  else update(change.id, (now) => (now.rev === change.rev ? { ...now, tried: false, problem: outcome.problem } : now));
}

/**
 * Sends everything that waits, in the order it was made. Stops when the connection does, and leaves
 * what needs an answer from the person. Says whether anything arrived.
 */
export async function sendWaiting(): Promise<boolean> {
  let some = false;
  // A change that was changed again on its way leaves a rest, which goes in the next round.
  for (let round = 0; round < 3; round++) {
    const ready = waiting.get().filter(({ problem }) => problem === null);
    for (const { id } of ready) {
      const change = waiting.get().find((one) => one.id === id);
      if (change === undefined || change.problem !== null) continue;
      const outcome = await attempt(change);
      if (outcome === 'later') return some;
      some ||= outcome === 'done';
    }
  }

  return some;
}

async function attempt(change: Change): Promise<'done' | 'problem' | 'later'> {
  const { id } = change;
  update(id, (now) => ({ ...now, tried: true, what: withSent(now.what) }));
  try {
    const outcome = await deliver(change);
    settle(change, outcome);

    return outcome.is;
  } catch (problem) {
    if (tryLater(problem)) {
      lost(problem);

      return 'later';
    }
    const message = problem instanceof Error ? problem.message : 'It could not be saved.';
    update(id, (now) => (now.rev === change.rev ? { ...now, tried: false, problem: { is: 'refused', message }, what: now.what.is === 'add' ? { ...now.what, sent: null } : now.what } : now));

    return 'problem';
  }
}

/**
 * Saves a change now if there is a connection, and otherwise keeps it. Throws what the server says is
 * wrong with it, so that a form can show it. Resolves to whether it is saved.
 */
export async function save(change: Change): Promise<boolean> {
  const before = waiting.get().find(({ id }) => id === change.id);
  if (connection.get() !== 'online' || !navigator.onLine) {
    keepForLater(change);

    return false;
  }
  if (before !== undefined) {
    queue(change);
    await sendWaiting();

    return !waiting.get().some(({ id }) => id === change.id);
  }
  try {
    const outcome = await deliver(change);
    if (outcome.is === 'done') return true;
    queue({ ...change, problem: outcome.problem });
  } catch (problem) {
    // Someone still at the form can press Save again when the server is busy.
    if (!(problem instanceof ApiError) || ![0, 401, 419].includes(problem.status)) throw problem;
    lost(problem);
    keepForLater({ ...change, tried: true, what: withSent(change.what) });
  }

  return false;
}

/** The person chose between two changes of the same parts, or what to do about a refusal. */
export function resolve(change: Change, choice: 'mine' | 'theirs' | 'drop'): void {
  const { what, problem, id } = change;
  if (choice === 'drop' || problem === null) return drop(id);
  if (problem.is === 'gone' && what.is === 'edit') {
    drop(id);
    // A new plan, because the old one cannot come back.
    return queue({ ...change, id: newId(), tried: false, problem: null, what: { is: 'add', body: what.body, sent: null } });
  }
  if (problem.is !== 'clash') return update(id, (now) => ({ ...now, problem: null }));
  if (what.is === 'delete') {
    return choice === 'theirs' ? drop(id) : update(id, (now) => ({ ...now, problem: null, what: { ...what, version: problem.version } }));
  }
  if (what.is !== 'edit') return drop(id);
  const { theirs, version, parts } = problem;
  // Either way, what only this person changed stays.
  const both = combine(what.before, what.body, theirs).body;
  const body = choice === 'mine' ? both : take(both, theirs, parts);
  if (sameBody(body, theirs)) return drop(id);
  update(id, (now) => ({ ...now, rev: now.rev + 1, problem: null, what: { is: 'edit', before: theirs, body, version, sent: null } }));
}
