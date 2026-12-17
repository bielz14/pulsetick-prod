import { authErrorCode, refreshTokens } from '../api/auth';
import type { AuthTokensResponse, IsoDateTime } from '../types';

/**
 * Auth session store (docs/api-contracts/auth.md), outside React so the axios
 * interceptors can use it.
 *
 * Storage: the whole session lives in localStorage, so it survives reloads and is
 * shared by all tabs. The access token is stored too (not only kept in memory):
 * a tab that finds the refresh token already rotated by another tab can then pick
 * up that tab's fresh access token instead of logging out.
 * Trade-off: any XSS can read the tokens; the refresh token being there already
 * makes that true regardless.
 *
 * Refresh tokens are single use, so refreshes are serialized:
 *  - in one tab: one in-flight promise shared by all callers;
 *  - across tabs: Web Locks (`navigator.locks`); inside the lock the latest
 *    session is re-read, and if another tab already refreshed, its tokens are used.
 */

export interface AuthSession {
  /** = access token `sub`. */
  userId: string;
  accessToken: string | null;
  /** Epoch ms. */
  accessExpiresAt: number;
  refreshToken: string;
  refreshTokenExpiresAt: IsoDateTime;
}

/** The refresh token is gone or rejected: the user has to log in again. */
export class SessionExpiredError extends Error {
  readonly code = 'session_expired';
  constructor() {
    super('Session expired, log in again');
    this.name = 'SessionExpiredError';
  }
}

const STORAGE_KEY = 'pulsetick:auth';
const LOCK_NAME = 'pulsetick:auth-refresh';
/** Refresh a bit before `exp`: covers clock skew and request latency. */
const EXPIRY_SKEW_MS = 30_000;

// ---------------------------------------------------------------- storage

function parseSession(raw: string | null): AuthSession | null {
  if (!raw) return null;
  let data: unknown;
  try {
    data = JSON.parse(raw);
  } catch {
    return null;
  }
  if (typeof data !== 'object' || data === null) return null;
  const s = data as Record<string, unknown>;
  if (
    typeof s.userId !== 'string' ||
    !(s.accessToken === null || typeof s.accessToken === 'string') ||
    typeof s.accessExpiresAt !== 'number' ||
    typeof s.refreshToken !== 'string' ||
    typeof s.refreshTokenExpiresAt !== 'string'
  ) {
    return null;
  }
  const session: AuthSession = {
    userId: s.userId,
    accessToken: s.accessToken,
    accessExpiresAt: s.accessExpiresAt,
    refreshToken: s.refreshToken,
    refreshTokenExpiresAt: s.refreshTokenExpiresAt,
  };
  // An expired refresh token can only produce refresh_token_invalid.
  return Date.parse(session.refreshTokenExpiresAt) > Date.now() ? session : null;
}

function readStored(): AuthSession | null {
  try {
    return parseSession(localStorage.getItem(STORAGE_KEY));
  } catch {
    return null;
  }
}

function writeStored(value: AuthSession | null): void {
  try {
    if (value) localStorage.setItem(STORAGE_KEY, JSON.stringify(value));
    else localStorage.removeItem(STORAGE_KEY);
  } catch {
    // Storage blocked: the session still works in this tab until reload.
  }
}

// ---------------------------------------------------------------- state

let session: AuthSession | null = readStored();
const listeners = new Set<() => void>();

function commit(next: AuthSession | null, persist: boolean): void {
  session = next;
  if (persist) writeStored(next);
  for (const listener of listeners) listener();
}

// Login / logout / refresh in another tab.
window.addEventListener('storage', (e) => {
  if (e.key === STORAGE_KEY || e.key === null) commit(readStored(), false);
});

export function subscribeSession(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

export function getSession(): AuthSession | null {
  return session;
}

/** Primitive snapshot for useSyncExternalStore: token refreshes don't re-render. */
export function getAuthUserId(): string | null {
  return session?.userId ?? null;
}

export function setSessionFromTokens(res: AuthTokensResponse): void {
  commit(
    {
      userId: res.userId,
      accessToken: res.accessToken,
      accessExpiresAt: Date.now() + res.expiresIn * 1000,
      refreshToken: res.refreshToken,
      refreshTokenExpiresAt: res.refreshTokenExpiresAt,
    },
    true,
  );
}

export function clearSession(): void {
  commit(null, true);
}

function hasFreshAccess(s: AuthSession): s is AuthSession & { accessToken: string } {
  return s.accessToken !== null && s.accessExpiresAt - EXPIRY_SKEW_MS > Date.now();
}

// ---------------------------------------------------------------- refresh

let inflight: Promise<string> | null = null;

/**
 * Get a new access token. `staleToken` is the token that is known to be bad
 * (expired or rejected); any other fresh token found in storage is reused.
 * Rejects with SessionExpiredError when the user must log in again; network /
 * 5xx errors are rethrown as is (the session stays, the caller may retry).
 */
export function refreshAccessToken(staleToken: string | null): Promise<string> {
  inflight ??= withRefreshLock(() => doRefresh(staleToken)).finally(() => {
    inflight = null;
  });
  return inflight;
}

async function withRefreshLock<T>(fn: () => Promise<T>): Promise<T> {
  if ('locks' in navigator && navigator.locks) return navigator.locks.request(LOCK_NAME, fn) as Promise<Awaited<T>>;
  return fn(); // old browsers: in-tab single flight only
}

async function doRefresh(staleToken: string | null): Promise<string> {
  // Another tab may have refreshed (or logged out) while we waited for the lock.
  const latest = readStored() ?? session;
  if (!latest) {
    commit(null, false);
    throw new SessionExpiredError();
  }
  if (hasFreshAccess(latest) && latest.accessToken !== staleToken) {
    if (latest !== session) commit(latest, false);
    return latest.accessToken;
  }

  try {
    const res = await refreshTokens(latest.refreshToken);
    setSessionFromTokens(res);
    return res.accessToken;
  } catch (err) {
    const code = authErrorCode(err);
    if (code === 'refresh_token_invalid' || code === 'invalid_request') {
      clearSession();
      throw new SessionExpiredError();
    }
    throw err;
  }
}

/** Access token for the next request: the current one, or a refreshed one if it is about to expire. */
export async function getValidAccessToken(): Promise<string | null> {
  const s = session;
  if (!s) return null;
  if (hasFreshAccess(s)) return s.accessToken;
  return refreshAccessToken(s.accessToken);
}
