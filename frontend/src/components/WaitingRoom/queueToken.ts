import type { IsoDateTime } from '../../types';

/**
 * Queue position token persisted in localStorage, so a reload neither loses the
 * user's identity in the line nor fires another join (write) at booking-node:
 * we resume with the read-only /queue-status poll and show the last known
 * position instantly.
 */
export interface QueueToken {
  v: 1;
  concertId: string;
  /** Owner (= access token `sub`): another account in the same browser gets its own place. */
  userId: string;
  joinedAt: IsoDateTime;
  /** Position right after joining: baseline for the progress bar. */
  initialPosition: number | null;
  lastPosition: number | null;
  lastTotal: number | null;
  admittedUntil: IsoDateTime | null;
}

const keyFor = (concertId: string): string => `pulsetick:queue:${concertId}`;

function isNumOrNull(v: unknown): v is number | null {
  return v === null || (typeof v === 'number' && Number.isFinite(v));
}

function isStrOrNull(v: unknown): v is string | null {
  return v === null || typeof v === 'string';
}

function parseToken(raw: string): QueueToken | null {
  let data: unknown;
  try {
    data = JSON.parse(raw);
  } catch {
    return null;
  }
  if (typeof data !== 'object' || data === null) return null;
  const t = data as Record<string, unknown>;
  if (
    t.v === 1 &&
    typeof t.concertId === 'string' &&
    typeof t.userId === 'string' &&
    typeof t.joinedAt === 'string' &&
    isNumOrNull(t.initialPosition) &&
    isNumOrNull(t.lastPosition) &&
    isNumOrNull(t.lastTotal) &&
    isStrOrNull(t.admittedUntil)
  ) {
    return {
      v: 1,
      concertId: t.concertId,
      userId: t.userId,
      joinedAt: t.joinedAt,
      initialPosition: t.initialPosition,
      lastPosition: t.lastPosition,
      lastTotal: t.lastTotal,
      admittedUntil: t.admittedUntil,
    };
  }
  return null;
}

/** Returns the token only if it belongs to this concert and this user. */
export function loadQueueToken(concertId: string, userId: string): QueueToken | null {
  try {
    const raw = localStorage.getItem(keyFor(concertId));
    if (!raw) return null;
    const token = parseToken(raw);
    if (!token || token.concertId !== concertId || token.userId !== userId) {
      localStorage.removeItem(keyFor(concertId));
      return null;
    }
    return token;
  } catch {
    return null;
  }
}

export function saveQueueToken(token: QueueToken): void {
  try {
    localStorage.setItem(keyFor(token.concertId), JSON.stringify(token));
  } catch {
    // Storage full/blocked: the queue still works, only reload-resume is lost.
  }
}

export function clearQueueToken(concertId: string): void {
  try {
    localStorage.removeItem(keyFor(concertId));
  } catch {
    // ignore
  }
}

export function newQueueToken(concertId: string, userId: string): QueueToken {
  return {
    v: 1,
    concertId,
    userId,
    joinedAt: new Date().toISOString(),
    initialPosition: null,
    lastPosition: null,
    lastTotal: null,
    admittedUntil: null,
  };
}
