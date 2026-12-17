import { useEffect, useMemo, useRef, useState } from 'react';
import { io, type Socket } from 'socket.io-client';
import { getSession, getValidAccessToken, refreshAccessToken, SessionExpiredError } from '../lib/authSession';
import { backoffDelay } from '../lib/backoff';
import { SeatStateStore, toSeatState } from '../lib/seatState';
import type {
  ClientToServerEvents,
  SeatLiveState,
  SeatStatusUpdate,
  SeatsUpdatePayload,
  ServerToClientEvents,
  SubscribeAckResponse,
} from '../types';

type HallSocket = Socket<ServerToClientEvents, ClientToServerEvents>;

/** nginx forwards /ws/* unchanged; realtime-node SOCKET_PATH default. */
const SOCKET_PATH = '/ws/socket.io';
const SUBSCRIBE_ACK_TIMEOUT_MS = 5_000;

export type ConnectionState =
  /** First connect / subscribe / snapshot in progress. */
  | 'connecting'
  /** Subscribed, live updates flowing. */
  | 'live'
  /** Connection lost, retrying with backoff. Seat colors may be stale. */
  | 'reconnecting'
  /** Browser reports no network. */
  | 'offline';

/**
 * Fallback full-status source, used only when the subscribe ack carries no snapshot
 * (realtime-node older than the hall snapshot). Must be a cheap read (Redis / cache),
 * never a blocking DB query on the peak path.
 */
export type SeatSnapshotLoader = (concertId: string, signal: AbortSignal) => Promise<SeatStatusUpdate[]>;

export interface UseSocketOptions {
  loadSnapshot?: SeatSnapshotLoader;
}

export interface UseSocketResult {
  /** Per-seat external store; components subscribe to single seats (useKeyedValue). */
  seats: SeatStateStore;
  connection: ConnectionState;
}

/**
 * Live seat statuses of one concert hall from realtime-node.
 *
 * - Updates go into a SeatStateStore, not React state: only seats whose status
 *   actually changed re-render (HallMap/Seat.tsx is React.memo + per-key subscription).
 * - Batches (`seats:update`, ≤ 1 per ~100 ms from the server) are coalesced
 *   per animation frame: latest status per seat wins, one store write per frame.
 * - Reconnect: Socket.io manager with exponential backoff + jitter; server-side
 *   kicks and failed subscribes are retried with our own backoff. On every connect
 *   the room is re-subscribed; the subscribe ack carries the hall snapshot (Redis,
 *   read after the join), which replaces the store before buffered updates go on top.
 * - Duplicate eventIds are already dropped by realtime-node; status updates are
 *   idempotent, so re-delivery is harmless here.
 */
export function useSocket(concertId: string | null, options: UseSocketOptions = {}): UseSocketResult {
  // New concert -> fresh store: seats of the previous hall never leak.
  const seats = useMemo(() => new SeatStateStore(), [concertId]);
  const [connection, setConnection] = useState<ConnectionState>('connecting');

  const loaderRef = useRef(options.loadSnapshot);
  useEffect(() => {
    loaderRef.current = options.loadSnapshot;
  }, [options.loadSnapshot]);

  useEffect(() => {
    if (!concertId) return;

    const socket: HallSocket = io({
      path: SOCKET_PATH,
      // realtime-node is websocket-only (no sticky sessions behind nginx).
      transports: ['websocket'],
      // auth.md §1: access token in the handshake. A function, so every (re)connect
      // sends a fresh token (getValidAccessToken refreshes an expired one).
      auth: (cb) => {
        void getValidAccessToken().then(
          (token) => {
            handshakeToken = token;
            cb({ token: token ?? '' });
          },
          () => {
            handshakeToken = null;
            cb({ token: '' });
          },
        );
      },
      autoConnect: false,
      reconnection: true,
      reconnectionDelay: 1_000,
      reconnectionDelayMax: 30_000,
      randomizationFactor: 0.5,
      timeout: 10_000,
    });

    let disposed = false;
    /** Access token sent in the latest handshake (to tell a stale token from a fresh one). */
    let handshakeToken: string | null = null;
    let authAttempt = 0;
    /** Updates are applied only after subscribe (+ snapshot) completed. */
    let synced = false;
    let preSync = new Map<string, SeatStatusUpdate>();
    let pending = new Map<string, SeatStatusUpdate>();
    let frame: number | null = null;
    let retryTimer: ReturnType<typeof setTimeout> | null = null;
    let subscribeAttempt = 0;
    let kickAttempt = 0;
    let snapshotAbort: AbortController | null = null;

    const apply = (updates: Iterable<SeatStatusUpdate>): void => {
      const entries: [string, SeatLiveState | undefined][] = [];
      for (const update of updates) {
        // Sold is terminal: never let a stale update resurrect a sold seat.
        if (seats.get(update.seatId)?.status === 'sold') continue;
        entries.push([update.seatId, toSeatState(update)]);
      }
      seats.setMany(entries);
    };

    const flush = (): void => {
      frame = null;
      const batch = pending;
      pending = new Map();
      apply(batch.values());
    };

    const scheduleFlush = (): void => {
      if (frame !== null) return;
      // rAF is paused in hidden tabs: flush right away instead of piling up.
      if (document.hidden) flush();
      else frame = requestAnimationFrame(flush);
    };

    const retryLater = (fn: () => void, delay: number): void => {
      if (retryTimer) clearTimeout(retryTimer);
      retryTimer = setTimeout(() => {
        retryTimer = null;
        if (!disposed) fn();
      }, delay);
    };

    const goLive = (): void => {
      synced = true;
      const buffered = preSync;
      preSync = new Map();
      apply(buffered.values());
      subscribeAttempt = 0;
      kickAttempt = 0;
      setConnection('live');
    };

    /** Full hall state -> store; updates received meanwhile (preSync) are newer: applied on top. */
    const applySnapshot = (snapshot: Iterable<SeatStatusUpdate>): void => {
      const next = new Map<string, SeatLiveState>();
      for (const item of snapshot) {
        const state = toSeatState(item);
        if (state) next.set(item.seatId, state);
      }
      seats.replaceAll(next);
      goLive();
    };

    const loadSnapshot = (): void => {
      const loader = loaderRef.current;
      if (!loader) {
        goLive();
        return;
      }
      snapshotAbort?.abort();
      const ctrl = new AbortController();
      snapshotAbort = ctrl;
      loader(concertId, ctrl.signal).then(
        (snapshot) => {
          if (disposed || ctrl.signal.aborted || !socket.connected) return;
          applySnapshot(snapshot);
        },
        () => {
          if (disposed || ctrl.signal.aborted) return;
          retryLater(loadSnapshot, backoffDelay(subscribeAttempt++));
        },
      );
    };

    const subscribe = (): void => {
      // Rejects on ack timeout; the server answers { ok:false } for bad ids / too many
      // rooms / snapshot_unavailable (Redis down: not subscribed, retry).
      const ack: Promise<SubscribeAckResponse> = socket
        .timeout(SUBSCRIBE_ACK_TIMEOUT_MS)
        .emitWithAck('concert:subscribe', concertId);
      ack.then(
        (res) => {
          if (disposed || !socket.connected) return;
          if (!res.ok) retryLater(subscribe, backoffDelay(subscribeAttempt++));
          else if (Array.isArray(res.seats)) applySnapshot(res.seats);
          else loadSnapshot();
        },
        () => {
          if (!disposed && socket.connected) retryLater(subscribe, backoffDelay(subscribeAttempt++));
        },
      );
    };

    const onUpdate = (payload: SeatsUpdatePayload): void => {
      if (payload.concertId !== concertId) return;
      const target = synced ? pending : preSync;
      for (const update of payload.seats) {
        target.delete(update.seatId); // keep order of the latest change
        target.set(update.seatId, update);
      }
      if (synced) scheduleFlush();
    };

    const onConnect = (): void => {
      authAttempt = 0;
      synced = false;
      preSync = new Map();
      setConnection('connecting');
      subscribe();
    };

    const onDisconnect = (reason: Socket.DisconnectReason): void => {
      synced = false;
      snapshotAbort?.abort();
      setConnection(navigator.onLine ? 'reconnecting' : 'offline');
      // After a server-side disconnect (deploy, scale-in) the manager does NOT
      // reconnect by itself: do it with jittered backoff to avoid a thundering herd.
      if (reason === 'io server disconnect') {
        retryLater(() => socket.connect(), backoffDelay(kickAttempt++));
      }
    };

    /**
     * Handshake rejected by realtime-node's auth middleware (auth.md §7:
     * message = token_missing | token_invalid | token_expired). Socket.io does NOT
     * auto-reconnect after a middleware rejection (`socket.active === false`), so:
     * refresh the token once and reconnect, with backoff against reject loops.
     * Transport errors (`socket.active === true`) are retried by the manager itself.
     */
    const onConnectError = (err: Error): void => {
      if (disposed) return;
      if (socket.active) {
        setConnection(navigator.onLine ? 'reconnecting' : 'offline');
        return;
      }
      setConnection('reconnecting');
      const reconnect = (): void => retryLater(() => socket.connect(), backoffDelay(authAttempt++));

      if (err.message === 'token_expired' || err.message === 'token_invalid') {
        refreshAccessToken(handshakeToken).then(reconnect, (refreshErr: unknown) => {
          // Session is gone: the app switches to the login screen and unmounts us.
          if (!(refreshErr instanceof SessionExpiredError)) reconnect();
        });
        return;
      }
      // token_missing with no session = logged out (login screen takes over).
      // Anything else (incl. token_missing after a failed refresh): retry later.
      if (err.message === 'token_missing' && !getSession()) return;
      reconnect();
    };

    const onOffline = (): void => setConnection('offline');
    const onOnline = (): void => {
      if (socket.connected) return;
      setConnection('reconnecting');
      socket.connect();
    };

    socket.on('connect', onConnect);
    socket.on('disconnect', onDisconnect);
    socket.on('connect_error', onConnectError);
    socket.on('seats:update', onUpdate);
    window.addEventListener('offline', onOffline);
    window.addEventListener('online', onOnline);

    setConnection('connecting');
    socket.connect();

    return () => {
      disposed = true;
      window.removeEventListener('offline', onOffline);
      window.removeEventListener('online', onOnline);
      if (retryTimer) clearTimeout(retryTimer);
      if (frame !== null) cancelAnimationFrame(frame);
      snapshotAbort?.abort();
      if (socket.connected) socket.emit('concert:unsubscribe', concertId);
      socket.removeAllListeners();
      socket.disconnect();
    };
  }, [concertId, seats]);

  return { seats, connection };
}
