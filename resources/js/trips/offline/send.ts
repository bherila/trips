import { ApiError, send } from '../api';
import type { Comment, Plan } from '../types';
import { combine, type PlanBody, sameBody, take, tidy } from './changes';
import { connection } from './connection';
import { arrived, type Change, drop, newId, posted, type Problem, queue, update, waiting } from './waiting';

/** Longer than this and we do not know whether it arrived. It is safe to send again. */
const PATIENCE = 20_000;

/** What the server answers when a plan is no longer what the person changed (PlanController::changed). */
interface Changed { plan: Plan; version: string }

/** `body` is what the plan says now, which may have parts from someone else. */
type Outcome = { is: 'done'; version: string | null; body: PlanBody | null } | { is: 'problem'; problem: Problem };

const changedNow = (problem: unknown): Changed | null => (problem instanceof ApiError && problem.status === 409 ? problem.data as Changed : null);

/** No answer, or one that says nothing about the change itself: it can still arrive later. */
export const tryLater = (problem: unknown) => problem instanceof ApiError && (problem.status === 0 || problem.status === 401 || problem.status === 419 || problem.status === 429 || problem.status >= 500);

function lost(problem: unknown): void {
  if (!(problem instanceof ApiError)) return;
  if (problem.status === 0) connection.set('offline');
  if (problem.status === 401) connection.set('signed-out');
}

/** Sends one change. Throws the server's refusal, except when someone else's change is the reason. */
async function deliver({ id, trip, what }: Change): Promise<Outcome> {
  if (what.is === 'add') {
    const { version } = await send<{ version: string }>('POST', `/trips/${trip}/plans`, { ...what.body, id }, PATIENCE);

    return { is: 'done', version, body: what.body };
  }
  if (what.is === 'comment') {
    posted(trip, await send<Comment>('POST', `/trips/${trip}/comments`, { body: what.text, id }, PATIENCE));

    return { is: 'done', version: null, body: null };
  }
  if (what.is === 'delete') {
    try {
      await send('DELETE', `/plans/${id}`, what.version === null ? undefined : { version: what.version }, PATIENCE);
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
  for (const { id } of waiting.get()) {
    const change = waiting.get().find((one) => one.id === id);
    if (change === undefined || change.problem !== null) continue;
    update(id, (now) => ({ ...now, tried: true, what: now.what.is === 'edit' ? { ...now.what, sent: now.what.sent ?? now.what.body } : now.what }));
    try {
      const outcome = await deliver(change);
      settle(change, outcome);
      some ||= outcome.is === 'done';
    } catch (problem) {
      if (tryLater(problem)) {
        lost(problem);
        break;
      }
      const message = problem instanceof Error ? problem.message : 'It could not be saved.';
      update(id, (now) => (now.rev === change.rev ? { ...now, tried: false, problem: { is: 'refused', message } } : now));
    }
  }

  return some;
}

/**
 * Saves a change now if there is a connection, and otherwise keeps it. Throws what the server says is
 * wrong with it, so that a form can show it. Resolves to whether it is saved.
 */
export async function save(change: Change): Promise<boolean> {
  const before = waiting.get().find(({ id }) => id === change.id);
  if (connection.get() !== 'online' || !navigator.onLine) {
    queue(change);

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
    const { what } = change;
    queue({ ...change, tried: true, what: what.is === 'edit' ? { ...what, sent: what.body } : what });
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
    return queue({ ...change, id: newId(), tried: false, problem: null, what: { is: 'add', body: what.body } });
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
