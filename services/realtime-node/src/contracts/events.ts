/**
 * TypeScript mirror of docs/api-contracts/events.json (copy of booking-node/src/contracts/events.ts).
 * Keep in sync with that file (and frontend/src/types/) on any schema change.
 */

/** Routing keys on the events exchange — equal to the event names in events.json. */
export const EventName = {
  SeatReserved: 'SeatReserved',
  SeatReleased: 'SeatReleased',
  OrderPaid: 'OrderPaid',
  SalesOpened: 'SalesOpened',
  SalesClosed: 'SalesClosed',
} as const;
export type EventName = (typeof EventName)[keyof typeof EventName];

export interface SeatReservedEvent {
  /** uuid, unique per event — consumers deduplicate by it. */
  eventId: string;
  concertId: string;
  seatId: string;
  userId: string;
  /** events.json "iso8601 with offset": instant when the seat lock expires (e.g. toISOString()). */
  expiresAt: string;
}

/** Why a held seat went back to sale. */
export type SeatReleaseReason = 'expired' | 'cancelled' | 'payment_failed';

export interface SeatReleasedEvent {
  /** uuid, unique per event — consumers deduplicate by it. */
  eventId: string;
  concertId: string;
  seatId: string;
  /** User who held the seat before release. */
  userId: string;
  reason: SeatReleaseReason;
  /** events.json "iso8601 with offset": instant when the seat was released (e.g. toISOString()). */
  releasedAt: string;
}

export interface OrderPaidEvent {
  eventId: string;
  orderId: string;
  concertId: string;
  seatIds: string[];
  userId: string;
}

/**
 * Published by core-symfony when a concert goes on sale (app:sales:open; a re-run on an
 * on_sale concert re-announces it). soldSeatIds = seats sold before the sale opened -
 * they enter the hall snapshot as "sold".
 */
export interface SalesOpenedEvent {
  /** uuid, unique per event — consumers deduplicate by it. */
  eventId: string;
  concertId: string;
  /** May be empty. */
  soldSeatIds: string[];
  /** "iso8601 with offset" */
  openedAt: string;
}

/** The concert stopped selling; its hall snapshot gets a TTL (HALL_TTL_AFTER_CLOSE_SEC). */
export interface SalesClosedEvent {
  /** uuid, unique per event. */
  eventId: string;
  concertId: string;
  /** "iso8601 with offset" */
  closedAt: string;
}

export interface EventPayloads {
  SeatReserved: SeatReservedEvent;
  SeatReleased: SeatReleasedEvent;
  OrderPaid: OrderPaidEvent;
  SalesOpened: SalesOpenedEvent;
  SalesClosed: SalesClosedEvent;
}
