import type { ChainableCommander, Redis } from 'ioredis';
import type { SeatStatusUpdate } from '../contracts/realtime.js';
import { metrics } from '../metrics.js';

/**
 * Current seat statuses of a hall, kept in Redis so a client that (re)subscribes gets
 * the full picture in one read — never a PostgreSQL query on the peak path.
 *
 *   key    hall:{concertId}          hash, no TTL while the concert sells (a sold seat must
 *                                    never "expire" back); after SalesClosed it expires in
 *                                    HALL_TTL_AFTER_CLOSE_SEC
 *
 * Seats sold before the sale opened (presale, comps) arrive as SalesOpened.soldSeatIds.
 *   field  seatId
 *   value  "sold" | "reserved" | "reserved|<expiresAt ISO-8601>"
 *
 * Only non-available seats are stored: "available" = no field (HDEL). A hall that is
 * mostly free stays small, and a missing field matches the frontend store, where a
 * missing key also means available.
 *
 * Consistency with the live stream (see SeatUpdateBatcher): a batch is written here
 * BEFORE it is published to the room, and a subscriber reads the hash AFTER joining
 * the room. So every change is either already in the snapshot or still on its way
 * to the socket — the client converges with no version numbers.
 */

export const hallKey = (concertId: string): string => `hall:${concertId}`;

export function encodeSeat(update: SeatStatusUpdate): string | null {
  switch (update.status) {
    case 'available':
      return null;
    case 'sold':
      return 'sold';
    case 'reserved':
      return update.expiresAt ? `reserved|${update.expiresAt}` : 'reserved';
  }
}

export function decodeSeat(seatId: string, raw: string): SeatStatusUpdate | null {
  const [status, expiresAt] = raw.split('|', 2) as [string, string | undefined];
  if (status === 'sold') return { seatId, status: 'sold' };
  if (status === 'reserved') return expiresAt ? { seatId, status: 'reserved', expiresAt } : { seatId, status: 'reserved' };
  return null; // unknown value: ignore rather than show something wrong
}

/**
 * Queue the snapshot writes of one batch: concertId -> latest update per seat, then a
 * TTL on the halls of closed concerts (after the writes, so a key created by this very
 * batch gets it too; later HSET / HDEL keep an existing TTL).
 */
export function writeSnapshot(
  pipeline: ChainableCommander,
  rooms: Map<string, Map<string, SeatStatusUpdate>>,
  closed: ReadonlySet<string> = new Set(),
  ttlAfterCloseSec = 0,
): number {
  let ops = 0;
  for (const [concertId, seats] of rooms) {
    const key = hallKey(concertId);
    const set: Record<string, string> = {};
    const del: string[] = [];
    for (const update of seats.values()) {
      const value = encodeSeat(update);
      if (value === null) del.push(update.seatId);
      else set[update.seatId] = value;
    }
    if (Object.keys(set).length > 0) {
      pipeline.hset(key, set);
      ops++;
    }
    if (del.length > 0) {
      pipeline.hdel(key, ...del);
      ops++;
    }
  }
  for (const concertId of closed) {
    pipeline.expire(hallKey(concertId), ttlAfterCloseSec);
    ops++;
  }
  return ops;
}

export interface HallSnapshotReaderOptions {
  /** Dedicated fail-fast client: big HGETALL replies must not delay the adapter's connection. */
  redis: Redis;
  /** Subscribes of one concert arriving within this window share one HGETALL. */
  coalesceMs: number;
  timeoutMs: number;
}

interface PendingRead {
  promise: Promise<SeatStatusUpdate[]>;
}

/**
 * Reads hall snapshots with request coalescing. At a flash-sale start thousands of
 * clients subscribe to the same concert within seconds; HGETALL of a big hall is O(N)
 * on Redis' single thread, so one read serves every subscribe that arrived before it
 * STARTED (never one that started earlier — that read could miss changes published
 * between it and the later join).
 */
export class HallSnapshotReader {
  private readonly pending = new Map<string, PendingRead>();

  constructor(private readonly opts: HallSnapshotReaderOptions) {}

  read(concertId: string): Promise<SeatStatusUpdate[]> {
    const waiting = this.pending.get(concertId);
    if (waiting) return waiting.promise;

    const promise = new Promise<SeatStatusUpdate[]>((resolve, reject) => {
      setTimeout(() => {
        // From here on, new subscribers need a fresh read.
        this.pending.delete(concertId);
        this.fetch(concertId).then(resolve, reject);
      }, this.opts.coalesceMs);
    });
    this.pending.set(concertId, { promise });
    return promise;
  }

  private async fetch(concertId: string): Promise<SeatStatusUpdate[]> {
    const end = metrics.snapshotReadDuration.startTimer();
    let timer: NodeJS.Timeout | undefined;
    try {
      const raw = await Promise.race([
        this.opts.redis.hgetall(hallKey(concertId)),
        new Promise<never>((_, reject) => {
          timer = setTimeout(() => reject(new Error(`snapshot read timeout (${this.opts.timeoutMs}ms)`)), this.opts.timeoutMs);
        }),
      ]);
      const seats: SeatStatusUpdate[] = [];
      for (const [seatId, value] of Object.entries(raw)) {
        const seat = decodeSeat(seatId, value);
        if (seat) seats.push(seat);
      }
      metrics.snapshotReads.inc({ result: 'ok' });
      return seats;
    } catch (err) {
      metrics.snapshotReads.inc({ result: 'error' });
      throw err;
    } finally {
      clearTimeout(timer);
      end();
    }
  }
}

