import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useCallback, useEffect, useRef, useState } from 'react';
import { getQueueStatus, joinQueue } from '../../api/booking';
import { httpStatus } from '../../api/http';
import { SessionExpiredError } from '../../lib/authSession';
import { backoffDelay } from '../../lib/backoff';
import type { IsoDateTime, QueueStatus } from '../../types';
import { clearQueueToken, loadQueueToken, newQueueToken, saveQueueToken, type QueueToken } from './queueToken';

export type QueuePhase =
  | { kind: 'joining' }
  | {
      kind: 'waiting';
      position: number;
      total: number;
      initialPosition: number;
      /** Estimated seconds until admission, null until there is enough data. */
      etaSec: number | null;
    }
  | { kind: 'admitted'; admittedUntil: IsoDateTime }
  | { kind: 'left'; reason: 'admission_expired' | 'dropped' };

export interface UseQueueResult {
  phase: QueuePhase;
  /** Last request failed; retrying with exponential backoff. */
  retrying: boolean;
  /** Fatal (non-retryable) error, e.g. invalid id. */
  fatalError: boolean;
  rejoin: () => void;
}

const BACKOFF = { baseMs: 1_000, maxMs: 30_000 } as const;

/** Poll slower when far from the head of the line: protects booking-node at peak. */
function pollInterval(position: number): number {
  const base = position <= 50 ? 2_000 : position <= 1_000 ? 5_000 : 10_000;
  return Math.round(base * (0.8 + Math.random() * 0.4)); // ±20% jitter
}

/**
 * 4xx (except timeout / rate limit) won't fix itself by retrying. 401 included: the
 * http interceptor already refreshed once; a lost session switches the app to login.
 */
function isRetryable(error: unknown): boolean {
  if (error instanceof SessionExpiredError) return false;
  const status = httpStatus(error);
  if (status === undefined) return true; // network error / timeout
  return status >= 500 || status === 408 || status === 429;
}

const retry = (_count: number, error: unknown): boolean => isRetryable(error);
const retryDelay = (attempt: number): number => backoffDelay(attempt, BACKOFF);

function initialPhase(token: QueueToken | null): QueuePhase {
  if (token?.lastPosition != null && token.lastTotal != null) {
    return {
      kind: 'waiting',
      position: token.lastPosition,
      total: token.lastTotal,
      initialPosition: token.initialPosition ?? token.lastPosition,
      etaSec: null,
    };
  }
  return { kind: 'joining' };
}

/**
 * `userId` (= access token `sub`, from the login response) is NOT sent to booking-node —
 * the server takes it from the token. It only scopes the local queue token and the query cache.
 */
export function useQueue(concertId: string, userId: string, onAdmitted: (until: IsoDateTime) => void): UseQueueResult {
  const queryClient = useQueryClient();
  const queryKey = ['queue-status', concertId, userId] as const;

  const tokenRef = useRef<QueueToken | null>(null);
  const [hasToken, setHasToken] = useState(() => {
    tokenRef.current = loadQueueToken(concertId, userId);
    return tokenRef.current !== null;
  });
  const [phase, setPhase] = useState<QueuePhase>(() => initialPhase(tokenRef.current));

  const onAdmittedRef = useRef(onAdmitted);
  useEffect(() => {
    onAdmittedRef.current = onAdmitted;
  }, [onAdmitted]);

  /** First observed (time, position) in this page session, for the ETA. */
  const rateBaseRef = useRef<{ t: number; position: number } | null>(null);
  const autoRejoinedRef = useRef(false);

  const persist = (patch: Partial<QueueToken>): void => {
    const next = { ...(tokenRef.current ?? newQueueToken(concertId, userId)), ...patch };
    tokenRef.current = next;
    saveQueueToken(next);
  };

  const join = useMutation({
    mutationFn: () => joinQueue({ concertId }),
    retry,
    retryDelay,
    onSuccess: (status) => {
      persist({});
      setHasToken(true);
      queryClient.setQueryData(queryKey, status);
    },
  });

  const isTerminal = phase.kind === 'admitted' || phase.kind === 'left';

  const status = useQuery({
    queryKey,
    queryFn: ({ signal }) => getQueueStatus({ concertId }, signal),
    enabled: hasToken && !isTerminal,
    retry,
    retryDelay,
    refetchInterval: (query) => {
      const data = query.state.data;
      return data?.status === 'waiting' ? pollInterval(data.position) : false;
    },
    refetchIntervalInBackground: true,
    // Tab switching by thousands of users must not turn into request bursts.
    refetchOnWindowFocus: false,
    staleTime: 0,
  });

  const { mutate: joinMutate } = join;

  const handleStatus = useCallback(
    (s: QueueStatus): void => {
      switch (s.status) {
        case 'waiting': {
          const now = Date.now();
          const base = rateBaseRef.current ?? (rateBaseRef.current = { t: now, position: s.position });
          const advanced = base.position - s.position;
          const elapsedSec = (now - base.t) / 1000;
          const etaSec = advanced > 0 && elapsedSec > 0 ? Math.round(s.position / (advanced / elapsedSec)) : null;

          const initialPosition = tokenRef.current?.initialPosition ?? s.position;
          persist({ initialPosition, lastPosition: s.position, lastTotal: s.total, admittedUntil: null });
          setPhase({ kind: 'waiting', position: s.position, total: s.total, initialPosition, etaSec });
          return;
        }
        case 'admitted': {
          persist({ admittedUntil: s.admittedUntil, lastPosition: null });
          setPhase({ kind: 'admitted', admittedUntil: s.admittedUntil });
          onAdmittedRef.current(s.admittedUntil);
          return;
        }
        case 'not_in_queue': {
          const until = tokenRef.current?.admittedUntil;
          if (until && Date.parse(until) <= Date.now()) {
            clearQueueToken(concertId);
            tokenRef.current = null;
            setPhase({ kind: 'left', reason: 'admission_expired' });
            return;
          }
          // Lost our place (e.g. stale token after a queue reset): one automatic re-join.
          if (!autoRejoinedRef.current) {
            autoRejoinedRef.current = true;
            setPhase({ kind: 'joining' });
            joinMutate();
            return;
          }
          setPhase({ kind: 'left', reason: 'dropped' });
          return;
        }
      }
    },
    // persist() only touches refs and the ids already listed here.
    [concertId, userId, joinMutate],
  );

  useEffect(() => {
    if (status.data) handleStatus(status.data);
  }, [status.data, status.dataUpdatedAt, handleStatus]);

  // No token -> enter the line once (guard survives StrictMode double effects).
  const joinStartedRef = useRef(false);
  useEffect(() => {
    if (hasToken || joinStartedRef.current) return;
    joinStartedRef.current = true;
    joinMutate();
  }, [hasToken, joinMutate]);

  const rejoin = useCallback(() => {
    autoRejoinedRef.current = false;
    rateBaseRef.current = null;
    clearQueueToken(concertId);
    tokenRef.current = null;
    setHasToken(false); // pause polling until the new join lands
    setPhase({ kind: 'joining' });
    joinMutate();
  }, [concertId, joinMutate]);

  const retrying = status.failureCount > 0 || join.failureCount > 0;
  const fatalError =
    (status.isError && !isRetryable(status.error)) || (join.isError && !isRetryable(join.error));

  return { phase, retrying, fatalError, rejoin };
}
