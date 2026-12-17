import type { Hold, HoldsResponse, QueueParams, QueueStatus, ReserveRequest, ReserveResponse } from '../types';
import { http } from './http';

const BASE = '/api/booking';

/** Idempotent: re-joining keeps the original place in line. */
export async function joinQueue(params: QueueParams, signal?: AbortSignal): Promise<QueueStatus> {
  const { data } = await http.post<QueueStatus>(`${BASE}/queue/join`, params, signal ? { signal } : {});
  return data;
}

/** Read-only, one Redis round trip on the server. */
export async function getQueueStatus(params: QueueParams, signal?: AbortSignal): Promise<QueueStatus> {
  const { data } = await http.get<QueueStatus>(`${BASE}/queue-status`, signal ? { params, signal } : { params });
  return data;
}

/** 201 on success; 403 (not admitted), 409 (ReserveConflictResponse), 503 otherwise. */
export async function reserveSeats(body: ReserveRequest): Promise<ReserveResponse> {
  const { data } = await http.post<ReserveResponse>(`${BASE}/reserve`, body);
  return data;
}

/**
 * GET /holds: seats the current user (token `sub`) holds right now in this concert,
 * so "my" seats survive a page reload. The server already drops lapsed / lost holds;
 * the client-side filter only covers clock skew and response latency.
 */
export async function getMyHolds(concertId: string, signal?: AbortSignal): Promise<Hold[]> {
  const { data } = await http.get<HoldsResponse>(
    `${BASE}/holds`,
    signal ? { params: { concertId }, signal } : { params: { concertId } },
  );
  const now = Date.now();
  return data.seats.filter((hold) => Date.parse(hold.expiresAt) > now);
}
