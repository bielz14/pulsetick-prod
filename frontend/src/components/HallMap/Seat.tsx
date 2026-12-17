import { memo } from 'react';
import { useKeyedValue } from '../../hooks/useSeatState';
import type { KeyedStore } from '../../lib/keyedStore';
import type { SeatStateStore } from '../../lib/seatState';
import type { HallSeat } from '../../types';
import { seatView } from './seatView';

export const SEAT_RADIUS = 6;

export interface SeatProps {
  seat: HallSeat;
  seats: SeatStateStore;
  selection: KeyedStore<true>;
  /** Seats held by the current user (realtime updates carry no userId). */
  ownHolds: KeyedStore<true>;
}

/**
 * One seat. All props are referentially stable for the lifetime of the map,
 * so React.memo never lets a parent render through; the seat re-renders only
 * when its own key changes in `seats`, `selection` or `ownHolds` (per-key subscriptions).
 *
 * No per-seat event handlers: clicks are delegated to the <svg> via data-seat-id.
 */
export const Seat = memo(function Seat({ seat, seats, selection, ownHolds }: SeatProps) {
  const state = useKeyedValue(seats, seat.id);
  const selected = useKeyedValue(selection, seat.id) === true;
  const ownHold = useKeyedValue(ownHolds, seat.id) === true;
  const view = seatView(state, selected, ownHold);

  return (
    <circle
      cx={seat.x}
      cy={seat.y}
      r={SEAT_RADIUS}
      className={`seat seat--${view}`}
      data-seat-id={seat.id}
      aria-label={`Сектор ${seat.section}, ряд ${seat.row}, место ${seat.number}`}
    />
  );
});
