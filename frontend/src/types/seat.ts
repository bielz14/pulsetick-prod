/**
 * Seat DTOs. SeatStatus (realtime.ts) mirrors services/core-symfony/src/Enum/SeatStatus.php.
 */
import type { IsoDateTime } from './events';
import type { SeatStatus } from './realtime';

/** Live status of one seat as tracked on the client. */
export type SeatLiveState =
  | { status: 'available' }
  | { status: 'reserved'; expiresAt: IsoDateTime | null }
  | { status: 'sold' };

export type { SeatStatus };

/**
 * Static seat geometry + attributes for rendering.
 * Fields id/section/row/number/priceCents mirror App\Entity\Seat
 * (row = `row_label`). x/y are hall-plan coordinates in viewBox units.
 */
export interface HallSeat {
  id: string;
  section: string;
  row: string;
  number: number;
  /** Minor units in the event currency. */
  priceCents: number;
  x: number;
  y: number;
}

export interface HallLayout {
  concertId: string;
  /** ISO 4217, same for all seats of the event. */
  currency: string;
  width: number;
  height: number;
  seats: HallSeat[];
}
