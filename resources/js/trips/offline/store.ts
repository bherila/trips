import * as React from 'react';

/** A value that several parts of the page show. */
export interface Store<T> { get: () => T; set: (next: T) => void; subscribe: (listener: () => void) => () => void }

export function createStore<T>(initial: T): Store<T> {
  let value = initial;
  const listeners = new Set<() => void>();

  return {
    get: () => value,
    set: (next) => {
      if (Object.is(next, value)) return;
      value = next;
      for (const listener of listeners) listener();
    },
    subscribe: (listener) => {
      listeners.add(listener);

      return () => { listeners.delete(listener); };
    },
  };
}

export function useStore<T>({ subscribe, get }: Store<T>): T {
  return React.useSyncExternalStore(subscribe, get);
}
