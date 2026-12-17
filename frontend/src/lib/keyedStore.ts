type Listener = () => void;
type ChangeListener = (changedKeys: readonly string[]) => void;

/**
 * External store with per-key subscriptions.
 *
 * A hall has 5000+ seats; React state for the whole map would re-render (or at
 * least re-diff) every seat on every update. Here each seat component subscribes
 * to its own key via useSyncExternalStore, so a batch of N changes wakes exactly
 * N components.
 */
export class KeyedStore<V> {
  private readonly values = new Map<string, V>();
  private readonly keyListeners = new Map<string, Set<Listener>>();
  private readonly changeListeners = new Set<ChangeListener>();

  get(key: string): V | undefined {
    return this.values.get(key);
  }

  keys(): IterableIterator<string> {
    return this.values.keys();
  }

  subscribe(key: string, listener: Listener): () => void {
    let set = this.keyListeners.get(key);
    if (!set) {
      set = new Set();
      this.keyListeners.set(key, set);
    }
    set.add(listener);
    return () => {
      set.delete(listener);
      if (set.size === 0) this.keyListeners.delete(key);
    };
  }

  /** Called once per applied batch with the keys that actually changed. */
  subscribeChanges(listener: ChangeListener): () => void {
    this.changeListeners.add(listener);
    return () => {
      this.changeListeners.delete(listener);
    };
  }

  /** Apply many updates, then notify. `undefined` deletes the key. */
  setMany(entries: Iterable<readonly [string, V | undefined]>): void {
    const changed: string[] = [];
    for (const [key, value] of entries) {
      const prev = this.values.get(key);
      if (prev === value) continue;
      if (value === undefined) this.values.delete(key);
      else this.values.set(key, value);
      changed.push(key);
    }
    this.notify(changed);
  }

  set(key: string, value: V | undefined): void {
    this.setMany([[key, value]]);
  }

  /** Replace the whole content (e.g. a fresh snapshot after reconnect). */
  replaceAll(next: ReadonlyMap<string, V>): void {
    const entries: [string, V | undefined][] = [];
    for (const key of this.values.keys()) {
      if (!next.has(key)) entries.push([key, undefined]);
    }
    for (const entry of next) entries.push(entry);
    this.setMany(entries);
  }

  clear(): void {
    this.setMany(Array.from(this.values.keys(), (key) => [key, undefined] as const));
  }

  private notify(changed: readonly string[]): void {
    if (changed.length === 0) return;
    for (const key of changed) {
      const set = this.keyListeners.get(key);
      if (set) for (const listener of set) listener();
    }
    for (const listener of this.changeListeners) listener(changed);
  }
}
