/**
 * TypeScript mirror of docs/api-contracts/events.json.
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
 * on_sale concert re-announces it). soldSeatIds = seats sold before the sale opened.
 */
export interface SalesOpenedEvent {
  /** uuid, unique per event — consumers deduplicate by it. */
  eventId: string;
  concertId: string;
  /** May be empty. */
  soldSeatIds: string[];
  /** events.json "iso8601 with offset". */
  openedAt: string;
}

/** Published by core-symfony when a concert stops selling (started, closed or cancelled). */
export interface SalesClosedEvent {
  /** uuid, unique per event — consumers deduplicate by it. */
  eventId: string;
  concertId: string;
  /** events.json "iso8601 with offset". */
  closedAt: string;
}

export interface EventPayloads {
  SeatReserved: SeatReservedEvent;
  SeatReleased: SeatReleasedEvent;
  OrderPaid: OrderPaidEvent;
  SalesOpened: SalesOpenedEvent;
  SalesClosed: SalesClosedEvent;
}

/**
 * Exact field set of every event in events.json. The mapped type forces each entry
 * to list every field of its interface and nothing else (a missing or extra key is
 * a compile error), so this list cannot drift from the interfaces above.
 * The publisher serializes only these fields, in this order.
 */
type FieldSet<T> = { readonly [K in keyof T]-?: true };

const CONTRACT_FIELD_SETS: { readonly [E in EventName]: FieldSet<EventPayloads[E]> } = {
  SeatReserved: { eventId: true, concertId: true, seatId: true, userId: true, expiresAt: true },
  SeatReleased: { eventId: true, concertId: true, seatId: true, userId: true, reason: true, releasedAt: true },
  OrderPaid: { eventId: true, orderId: true, concertId: true, seatIds: true, userId: true },
  SalesOpened: { eventId: true, concertId: true, soldSeatIds: true, openedAt: true },
  SalesClosed: { eventId: true, concertId: true, closedAt: true },
};

export const CONTRACT_FIELDS: { readonly [E in EventName]: readonly string[] } = {
  SeatReserved: Object.keys(CONTRACT_FIELD_SETS.SeatReserved),
  SeatReleased: Object.keys(CONTRACT_FIELD_SETS.SeatReleased),
  OrderPaid: Object.keys(CONTRACT_FIELD_SETS.OrderPaid),
  SalesOpened: Object.keys(CONTRACT_FIELD_SETS.SalesOpened),
  SalesClosed: Object.keys(CONTRACT_FIELD_SETS.SalesClosed),
};
