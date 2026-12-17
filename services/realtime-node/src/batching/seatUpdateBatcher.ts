import type { Redis } from 'ioredis';
import type { EventName, EventPayloads } from '../contracts/events.js';
import { type SeatStatusUpdate, concertRoom } from '../contracts/realtime.js';
import type { Logger } from '../logger.js';
import { metrics } from '../metrics.js';
import { writeSnapshot } from '../snapshot/hallSnapshot.js';
import type { RealtimeServer } from '../sockets/server.js';

/** A validated contract event (docs/api-contracts/events.json). */
export type SeatEvent = { [E in EventName]: { name: E; payload: EventPayloads[E] } }[EventName];

/** One RabbitMQ delivery waiting in the buffer; settled only after its batch is emitted. */
export interface BufferedMessage {
  event: SeatEvent;
  /** Identifies the AMQP channel the delivery came from (deliveries die with their channel). */
  source: unknown;
  ack(): void;
}

export interface SeatUpdateBatcherOptions {
  io: RealtimeServer;
  /** The adapter's pub client: emits and the dedup/barrier pipeline share one connection. */
  redis: Redis;
  logger: Logger;
  intervalMs: number;
  maxBatchSize: number;
  dedupTtlSec: number;
  /** TTL of a hall snapshot once SalesClosed arrived. */
  hallTtlAfterCloseSec: number;
}

const dedupKey = (eventId: string): string => `realtime:processed:${eventId}`;

/**
 * Buffers seat events and flushes them every `intervalMs`:
 *   1. drops events already processed (dedup by eventId in Redis — consumers must be idempotent);
 *   2. coalesces the rest into the latest status per seat, grouped by concert
 *      (SalesOpened.soldSeatIds count as sold; SalesClosed only gives the hall a TTL);
 *   3. writes those statuses into the hall snapshot (hall:{concertId}) and waits for Redis
 *      to confirm — BEFORE emitting, so a client that joins and then reads the snapshot
 *      can never fall between "already published" and "not yet in the snapshot";
 *   4. emits one `seats:update` per concert room through the Redis adapter;
 *   5. marks eventIds processed with a pipeline on the SAME Redis connection the adapter
 *      PUBLISHed on — Redis answers in order, so a successful reply proves the PUBLISHes
 *      were executed (the adapter itself never surfaces the publish result);
 *   6. only then acks the RabbitMQ messages.
 * On failure the batch goes back to the front of the buffer and is retried with backoff,
 * so nothing is acked that was not emitted. A retry may re-emit (status updates are idempotent).
 */
export class SeatUpdateBatcher {
  private buffer: BufferedMessage[] = [];
  private timer: NodeJS.Timeout | null = null;
  private flushing: Promise<void> | null = null;
  private retryAttempt = 0;
  private pausedUntil = 0;

  constructor(private readonly opts: SeatUpdateBatcherOptions) {}

  get size(): number {
    return this.buffer.length;
  }

  start(): void {
    if (this.timer) return;
    this.timer = setInterval(() => void this.flush(), this.opts.intervalMs);
  }

  stop(): void {
    if (this.timer) clearInterval(this.timer);
    this.timer = null;
  }

  add(message: BufferedMessage): void {
    this.buffer.push(message);
    if (this.buffer.length >= this.opts.maxBatchSize) void this.flush();
  }

  /** Forget deliveries of a dead channel: they can no longer be acked and will be redelivered. */
  discard(source: unknown): void {
    const before = this.buffer.length;
    this.buffer = this.buffer.filter((m) => m.source !== source);
    const dropped = before - this.buffer.length;
    if (dropped > 0) this.opts.logger.warn({ dropped }, 'Discarded buffered messages of a closed channel');
  }

  /** Flush everything that is buffered (graceful shutdown). Gives up after `timeoutMs`. */
  async drain(timeoutMs: number): Promise<void> {
    const deadline = Date.now() + timeoutMs;
    while ((this.buffer.length > 0 || this.flushing) && Date.now() < deadline) {
      this.pausedUntil = 0;
      await (this.flushing ?? this.flush());
      if (this.buffer.length > 0 && this.opts.redis.status !== 'ready') {
        await new Promise((r) => setTimeout(r, 50));
      }
    }
  }

  flush(): Promise<void> {
    if (this.flushing) return this.flushing;
    if (this.buffer.length === 0 || Date.now() < this.pausedUntil) return Promise.resolve();
    // Redis down: keep buffering (bounded by prefetch) instead of nack-requeue hot loops.
    if (this.opts.redis.status !== 'ready') return Promise.resolve();

    const batch = this.buffer.splice(0, this.opts.maxBatchSize);
    const endTimer = metrics.flushDuration.startTimer();
    this.flushing = this.process(batch)
      .then(() => {
        endTimer();
        this.retryAttempt = 0;
      })
      .catch((err: unknown) => {
        // Keep order: failed batch goes back in front of what arrived meanwhile.
        this.buffer = batch.concat(this.buffer);
        metrics.flushFailures.inc();
        const delay = Math.min(5_000, 100 * 2 ** this.retryAttempt++);
        this.pausedUntil = Date.now() + delay;
        this.opts.logger.error({ err, size: batch.length, retryInMs: delay }, 'Seat batch flush failed');
      })
      .finally(() => {
        this.flushing = null;
      });
    return this.flushing;
  }

  private async process(batch: BufferedMessage[]): Promise<void> {
    const { redis, io, dedupTtlSec } = this.opts;

    const ids = [...new Set(batch.map((m) => m.event.payload.eventId))];
    const seen = await redis.mget(ids.map(dedupKey));
    const fresh = new Set(ids.filter((_, i) => seen[i] === null));

    // concertId -> seatId -> latest update. Map keeps first-insertion order of seats.
    const rooms = new Map<string, Map<string, SeatStatusUpdate>>();
    const closed = new Set<string>();
    const applied = new Set<string>();
    for (const { event } of batch) {
      const id = event.payload.eventId;
      if (!fresh.has(id) || applied.has(id)) continue; // already processed or duplicate in batch
      applied.add(id);
      if (event.name === 'SalesClosed') closed.add(event.payload.concertId);
      else applyEvent(rooms, event);
    }

    // Snapshot first (see class doc). A retry rewrites the same values: idempotent.
    const snapshot = redis.pipeline();
    if (writeSnapshot(snapshot, rooms, closed, this.opts.hallTtlAfterCloseSec) > 0) {
      const written = await snapshot.exec();
      const snapErr = written?.find(([err]) => err);
      if (!written || snapErr) throw snapErr?.[0] ?? new Error('Snapshot pipeline returned no result');
    }

    const ts = Date.now();
    let emits = 0;
    let seatUpdates = 0;
    for (const [concertId, seats] of rooms) {
      if (seats.size === 0) continue;
      io.to(concertRoom(concertId)).emit('seats:update', { concertId, seats: [...seats.values()], ts });
      emits++;
      seatUpdates += seats.size;
    }

    // Barrier + dedup mark. Sent after the adapter's PUBLISHes on the same connection.
    const pipeline = redis.pipeline();
    for (const id of fresh) pipeline.set(dedupKey(id), '1', 'EX', dedupTtlSec);
    pipeline.ping(); // keeps the barrier even when every event in the batch was a duplicate
    const results = await pipeline.exec();
    const failed = results?.find(([err]) => err);
    if (!results || failed) throw failed?.[0] ?? new Error('Redis pipeline returned no result');

    for (const message of batch) message.ack();

    const duplicates = batch.length - applied.size;
    metrics.roomEmits.inc(emits);
    metrics.seatUpdatesEmitted.inc(seatUpdates);
    metrics.duplicatesDropped.inc(duplicates);
    this.opts.logger.debug({ messages: batch.length, rooms: rooms.size, duplicates }, 'Seat batch emitted');
  }
}

type SeatChangeEvent = Exclude<SeatEvent, { name: 'SalesClosed' }>;

function applyEvent(rooms: Map<string, Map<string, SeatStatusUpdate>>, event: SeatChangeEvent): void {
  const { concertId } = event.payload;
  let seats = rooms.get(concertId);
  if (!seats) rooms.set(concertId, (seats = new Map()));

  // delete + set moves the seat to the end so the emitted order follows the latest change.
  const put = (update: SeatStatusUpdate): void => {
    seats.delete(update.seatId);
    seats.set(update.seatId, update);
  };

  switch (event.name) {
    case 'SeatReserved':
      // Empty expiresAt = producer sent an unusable date: show the hold without a countdown.
      put(
        event.payload.expiresAt
          ? { seatId: event.payload.seatId, status: 'reserved', expiresAt: event.payload.expiresAt }
          : { seatId: event.payload.seatId, status: 'reserved' },
      );
      break;
    case 'SeatReleased':
      put({ seatId: event.payload.seatId, status: 'available' });
      break;
    case 'OrderPaid':
      for (const seatId of event.payload.seatIds) put({ seatId, status: 'sold' });
      break;
    case 'SalesOpened':
      // Sold before the sale opened (presale, comps): same final status as OrderPaid.
      for (const seatId of event.payload.soldSeatIds) put({ seatId, status: 'sold' });
      break;
  }
}
