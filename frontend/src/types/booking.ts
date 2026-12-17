/**
 * booking-node HTTP DTOs (nginx: /api/booking/* -> booking-node).
 * Mirror services/booking-node/src/routes/{queue,reserve,holds}.ts and
 * services/booking-node/src/services/queueManager.ts (QueueStatus).
 *
 * Every route requires `Authorization: Bearer <accessToken>` (docs/api-contracts/auth.md);
 * userId is taken from the token's `sub` only and is never sent by the client.
 * 401 bodies are AuthErrorResponse (./auth).
 */
import type { IsoDateTime } from './events';

/** Ids are embedded into Redis keys: booking-node rejects anything else. */
export const ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/;

export interface QueueParams {
  concertId: string;
}

export type QueueStatus =
  | { status: 'admitted'; admittedUntil: IsoDateTime }
  | { status: 'waiting'; position: number; total: number }
  | { status: 'not_in_queue' }
  /** POST /queue/join answers this with HTTP 410: the concert stopped selling (SalesClosed). */
  | { status: 'sales_closed' };

export interface ReserveRequest {
  concertId: string;
  seatIds: string[];
}

/** 201 */
export interface ReserveResponse {
  concertId: string;
  seatIds: string[];
  expiresAt: IsoDateTime;
}

/** One live hold of the current user (booking-node UserHold, expiresAt serialized). */
export interface Hold {
  seatId: string;
  /** When the hold (seat lock) expires. */
  expiresAt: IsoDateTime;
}

/**
 * 200 of GET /holds?concertId= (services/booking-node/src/routes/holds.ts):
 * the current user's (token `sub`) live holds in one concert. Only holds whose
 * lock still belongs to the user; `Cache-Control: no-store`.
 */
export interface HoldsResponse {
  concertId: string;
  seats: Hold[];
}

/** 409 */
export interface ReserveConflictResponse {
  error: string;
  takenSeatIds: string[];
}

/** 403 / 503. `error` is human-readable text, not a code (see RESERVE_403_ERRORS). */
export interface BookingErrorResponse {
  error: string;
}

/** Exact 403 texts of POST /reserve (services/booking-node/src/routes/reserve.ts). */
export const RESERVE_403_ERRORS = {
  notAdmitted: 'Not admitted from the waiting queue',
  seatLimit: 'Seat limit per admission reached',
} as const;
