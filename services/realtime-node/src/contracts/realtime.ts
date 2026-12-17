/**
 * Socket.io contract between realtime-node and the browser.
 * Mirrored in frontend/src/types/realtime.ts — keep both in sync.
 */

export type SeatStatus = 'available' | 'reserved' | 'sold';

export interface SeatStatusUpdate {
  seatId: string;
  status: SeatStatus;
  /** Only for status "reserved": ISO-8601 instant the hold expires. */
  expiresAt?: string;
}

/** Server -> client, emitted at most once per batch interval per concert room. */
export interface SeatsUpdatePayload {
  concertId: string;
  /** Latest status per seat within the batch (one entry per seatId). */
  seats: SeatStatusUpdate[];
  /** Server time (epoch ms) when the batch was emitted. */
  ts: number;
}

export type AckResponse = { ok: true } | { ok: false; error: string };

/**
 * Answer to concert:subscribe: the hall snapshot, read from Redis AFTER the socket
 * joined the room. Only non-available seats are listed — a seat that is not in
 * `seats` is available. Every change not yet in the snapshot is delivered later
 * as `seats:update`, so: buffer updates until this ack, replace the hall state
 * with `seats`, then apply the buffered updates on top.
 * error "snapshot_unavailable": Redis unreachable — the socket is NOT subscribed; retry.
 */
export type SubscribeAckResponse =
  | {
      ok: true;
      seats: SeatStatusUpdate[];
      /** Server time (epoch ms) when the snapshot was read. */
      ts: number;
    }
  | { ok: false; error: string };

export interface ServerToClientEvents {
  'seats:update': (payload: SeatsUpdatePayload) => void;
}

export interface ClientToServerEvents {
  'concert:subscribe': (concertId: string, ack?: (res: SubscribeAckResponse) => void) => void;
  'concert:unsubscribe': (concertId: string, ack?: (res: AckResponse) => void) => void;
}

/** Room naming rule from CLAUDE.md: socket.join('event:' + eventId). */
export const concertRoom = (concertId: string): string => `event:${concertId}`;

const CONCERT_ID_RE = /^[A-Za-z0-9_-]{1,64}$/;
export const isValidConcertId = (value: unknown): value is string =>
  typeof value === 'string' && CONCERT_ID_RE.test(value);
