/**
 * Mirror of docs/api-contracts/events.json (RabbitMQ domain events).
 * Keep in sync with that file and services/booking-node/src/contracts/events.ts
 * on any schema change.
 */

/** uuid string. In these events `eventId` is the message id (dedup key), NOT the concert id. */
export type Uuid = string;
/** events.json "iso8601 with offset": ISO-8601 instant with Z or ±hh:mm, e.g. "2026-11-18T19:30:00.000Z". */
export type IsoDateTime = string;

/** Event names; equal to the RabbitMQ routing keys. */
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
  eventId: Uuid;
  concertId: string;
  seatId: string;
  userId: string;
  /** When the seat lock expires. */
  expiresAt: IsoDateTime;
}

/** Why a held seat went back to sale. */
export type SeatReleaseReason = 'expired' | 'cancelled' | 'payment_failed';

export interface SeatReleasedEvent {
  /** uuid, unique per event — consumers deduplicate by it. */
  eventId: Uuid;
  concertId: string;
  seatId: string;
  /** User who held the seat before release. */
  userId: string;
  reason: SeatReleaseReason;
  releasedAt: IsoDateTime;
}

export interface OrderPaidEvent {
  /** uuid, unique per event — consumers deduplicate by it. */
  eventId: Uuid;
  orderId: string;
  concertId: string;
  seatIds: string[];
  userId: string;
}

/**
 * The concert went on sale (or was re-announced while on sale). soldSeatIds = seats
 * already sold before the sale opened (presale, comps); may be empty.
 */
export interface SalesOpenedEvent {
  /** uuid, unique per event — consumers deduplicate by it. */
  eventId: Uuid;
  concertId: string;
  soldSeatIds: string[];
  openedAt: IsoDateTime;
}

/** The concert stopped selling (started, closed or cancelled); booking refuses new holds. */
export interface SalesClosedEvent {
  /** uuid, unique per event — consumers deduplicate by it. */
  eventId: Uuid;
  concertId: string;
  closedAt: IsoDateTime;
}

export interface EventPayloads {
  SeatReserved: SeatReservedEvent;
  SeatReleased: SeatReleasedEvent;
  OrderPaid: OrderPaidEvent;
  SalesOpened: SalesOpenedEvent;
  SalesClosed: SalesClosedEvent;
}
