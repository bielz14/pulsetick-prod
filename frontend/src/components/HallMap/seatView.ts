import type { SeatLiveState } from '../../types';

export type SeatView = 'available' | 'selected' | 'mine' | 'reserved' | 'sold';

/** `ownHold`: this seat is in one of the current user's successful reservations. */
export function seatView(state: SeatLiveState | undefined, selected: boolean, ownHold: boolean): SeatView {
  if (!state) return selected ? 'selected' : 'available';
  switch (state.status) {
    case 'available':
      return selected ? 'selected' : 'available';
    case 'sold':
      return 'sold';
    case 'reserved':
      return ownHold ? 'mine' : 'reserved';
  }
}

export function isSelectable(state: SeatLiveState | undefined): boolean {
  return !state || state.status === 'available';
}
