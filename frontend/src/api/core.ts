import type { HallLayout } from '../types';
import { http } from './http';

/**
 * Static hall plan (geometry + prices). Cacheable, does not change during a sale;
 * live statuses come over the socket (useSocket), never from this endpoint.
 *
 * NOTE: core-symfony does not expose this endpoint yet; the path and the x/y
 * coordinates in HallSeat are the frontend's proposal.
 */
export async function fetchHallLayout(concertId: string, signal?: AbortSignal): Promise<HallLayout> {
  const { data } = await http.get<HallLayout>(
    `/api/events/${encodeURIComponent(concertId)}/hall`,
    signal ? { signal } : {},
  );
  return data;
}
