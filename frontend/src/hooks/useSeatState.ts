import { useCallback, useSyncExternalStore } from 'react';
import type { KeyedStore } from '../lib/keyedStore';

/**
 * Subscribe a component to exactly one key of a KeyedStore.
 * Re-renders only when that key changes.
 */
export function useKeyedValue<V>(store: KeyedStore<V>, key: string): V | undefined {
  const subscribe = useCallback((cb: () => void) => store.subscribe(key, cb), [store, key]);
  const read = useCallback(() => store.get(key), [store, key]);
  return useSyncExternalStore(subscribe, read, read);
}
