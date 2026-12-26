import { keptAt } from './offline/connection';
import { generation, keepPage } from './offline/keep';
import { createStore } from './offline/store';
import type { Comment } from './types';

/** The comments as the server last had them, and when this page asked (performance.now()). */
export const latestComments = createStore<{ comments: Comment[]; asked: number } | null>(null);

/**
 * After a change, fetch this page again: swap the part the server renders, and hand back the data that
 * React shows the rest from. The reader keeps their place.
 */
let latest = 0;

/** This page as the server and the copies on this device know it: only the browser knows the part that is open. */
function pageUrl(): string {
  const url = new URL(window.location.href);
  url.searchParams.delete('part');

  return url.href;
}

export async function refreshLive(): Promise<string | null> {
  const mine = ++latest;
  const began = performance.now();
  const asked = generation().catch(() => null);
  const url = pageUrl();
  const response = await fetch(url, { credentials: 'same-origin', signal: AbortSignal.timeout(10_000), headers: { Accept: 'text/html' } });
  // Reloading would show the saved copy, which would come here again.
  if (response.status >= 500 || [408, 429].includes(response.status)) throw new Error('The server could not answer.');
  if (!response.ok || (response.redirected && new URL(response.url).origin === window.location.origin)) {
    window.location.reload();
    return null;
  }
  if (response.redirected) throw new Error('The request left Trips.');
  const copy = 'caches' in window ? response.clone() : null;
  const page = new DOMParser().parseFromString(await response.text(), 'text/html');
  // A newer refresh has started: its answer is the one to show.
  if (mine !== latest) return null;
  const next = page.getElementById('live');
  if (!next) throw new Error('Did not receive a Trips page.');
  if (copy !== null) void asked.then((from) => (from === null ? undefined : keepPage(url, copy, from))).catch(() => {});
  keptAt.set(null);
  const current = document.getElementById('live');
  if (current) current.replaceWith(document.adoptNode(next));
  document.title = page.title;
  const comments = page.getElementById('comments')?.dataset.comments;
  if (comments) latestComments.set({ comments: JSON.parse(comments) as Comment[], asked: began });

  return page.getElementById('trip-app')?.getAttribute('data-props') ?? null;
}

/** Start loading a page when someone points at or touches its link. */
export function prefetchOnIntent(): void {
  const done = new Set<string>();
  const start = (event: Event) => {
    const link = (event.target as Element | null)?.closest?.('a[data-prefetch]');
    if (!(link instanceof HTMLAnchorElement) || done.has(link.href)) return;
    done.add(link.href);
    const hint = document.createElement('link');
    hint.rel = 'prefetch';
    hint.href = link.href;
    document.head.append(hint);
  };
  document.addEventListener('pointerover', start, { passive: true });
  document.addEventListener('touchstart', start, { passive: true });
}
