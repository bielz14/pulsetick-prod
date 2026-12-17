/**
 * Mirror of services/realtime-node/src/contracts/realtime.ts (Socket.io contract).
 * Connect with: io(origin, { path: '/ws/socket.io', transports: ['websocket'] }), then
 * emit concert:subscribe with an ack to get the hall snapshot (a handshake
 * `auth: { concertId }` subscription joins the room but returns no snapshot).
 */

export type SeatStatus = 'available' | 'reserved' | 'sold';

export interface SeatStatusUpdate {
  seatId: string;
  status: SeatStatus;
  /** Only for status "reserved": ISO-8601 instant the hold expires. */
  expiresAt?: string;
}

/** Server -> client, emitted at most once per ~100 ms per concert room. */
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
