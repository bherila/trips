import { keptAt } from './offline/connection';
import { generation, keepPage } from './offline/keep';

/**
 * After a change, fetch this page again: swap the part the server renders, and hand back the data that
 * React shows the rest from. The reader keeps their place.
 */
let latest = 0;

export async function refreshLive(): Promise<string | null> {
  const mine = ++latest;
  const asked = generation().catch(() => null);
  const response = await fetch(window.location.href, { credentials: 'same-origin', headers: { Accept: 'text/html' } });
  // Reloading would show the saved copy, which would come here again.
  if (response.status >= 500) throw new Error('The server could not answer.');
  if (!response.ok || response.redirected) {
    window.location.reload();
    return null;
  }
  const copy = 'caches' in window ? response.clone() : null;
  const page = new DOMParser().parseFromString(await response.text(), 'text/html');
  // A newer refresh has started: its answer is the one to show.
  if (mine !== latest) return null;
  if (copy !== null) void asked.then((from) => (from === null ? undefined : keepPage(window.location.href, copy, from))).catch(() => {});
  keptAt.set(null);
  const next = page.getElementById('live');
  const current = document.getElementById('live');
  if (next && current) current.replaceWith(document.adoptNode(next));
  document.title = page.title;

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
