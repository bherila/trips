import { createStore } from './store';

/** Whether the server can be reached and knows who this is. */
export type Connection = 'online' | 'offline' | 'signed-out';

/** When this page was saved, if it is a copy from this device and not what the server says now. */
export const keptAt = createStore<string | null>(document.documentElement.dataset.keptAt ?? null);

/** A saved copy is only shown when the server did not answer. */
export const connection = createStore<Connection>(navigator.onLine && keptAt.get() === null ? 'online' : 'offline');
