import type { SeatLiveState, SeatStatusUpdate } from '../types';
import { KeyedStore } from './keyedStore';

/**
 * Live seat statuses of one hall. A missing key means "available", so a hall of
 * 5000 free seats costs nothing until seats start changing.
 */
export class SeatStateStore extends KeyedStore<SeatLiveState> {}

const SOLD: SeatLiveState = { status: 'sold' };

/** realtime-node `SeatStatusUpdate` -> store value (`undefined` = available / delete key). */
export function toSeatState(update: SeatStatusUpdate): SeatLiveState | undefined {
  switch (update.status) {
    case 'available':
      return undefined;
    case 'sold':
      return SOLD;
    case 'reserved':
      return { status: 'reserved', expiresAt: update.expiresAt ?? null };
  }
}
