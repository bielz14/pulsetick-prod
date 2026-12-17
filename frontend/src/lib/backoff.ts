export interface BackoffOptions {
  baseMs?: number;
  maxMs?: number;
}

/**
 * Exponential backoff with "full jitter": random in [0, min(max, base * 2^attempt)].
 * Jitter matters here: after an outage thousands of clients must not retry in lockstep.
 */
export function backoffDelay(attempt: number, { baseMs = 1000, maxMs = 30_000 }: BackoffOptions = {}): number {
  const cap = Math.min(maxMs, baseMs * 2 ** Math.max(0, attempt));
  return Math.round(Math.random() * cap);
}
